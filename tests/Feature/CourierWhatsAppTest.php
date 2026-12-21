<?php

namespace Tests\Feature;

use App\Actions\ParcelDeliveries;
use App\Actions\RunSheets;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\ConsignmentStatus as Status;
use App\Models\CourierSetting;
use App\Models\CustomerNotification;
use App\Models\ShopChannelConnection;
use App\Models\WhatsAppContact;
use App\Services\WhatsApp\WhatsAppChatbot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/** A courier's WhatsApp: a tracking number answered with where the parcel is, and the code some shippers want asked for at the door. */
class CourierWhatsAppTest extends TestCase
{
    use RefreshDatabase, RunsCourier, WhatsAppFixtures;

    private const RECEIVER = '923001234567';

    private const STRANGER = '923339999999';

    private ShopChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        Storage::fake('local');
        $this->whatsappIntegration();
        $this->fakeGraph();
        $this->setUpCourier();
        $this->shop->update(['whatsapp_messaging_enabled' => true]);
        $this->connection = ShopChannelConnection::create([
            'shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900', 'display_name' => 'City Riders',
            'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now(),
        ]);
    }

    private function ask(string $text, string $from = self::RECEIVER): string
    {
        (new WhatsAppChatbot($this->connection->fresh()))->handleInbound($this->textMessage($from, $text), 'Someone');

        return $this->last();
    }

    private function last(): string
    {
        $body = collect($this->sentBodies())->last();

        return (string) ($body['text']['body'] ?? $body['interactive']['body']['text'] ?? json_encode($body));
    }

    public function test_a_tracking_number_gets_its_status_however_it_is_typed(): void
    {
        $parcel = $this->book();
        $digits = substr($parcel->tracking_number, 2);

        foreach ([$parcel->tracking_number, strtolower($parcel->tracking_number), 'CI '.$digits, $digits, 'where is '.$parcel->tracking_number.'?', substr($digits, 0, 3).' '.substr($digits, 3, 3).' '.substr($digits, 6), 'parcel no '.$digits] as $text) {
            $reply = $this->ask($text);
            $this->assertStringContainsString($parcel->tracking_number, $reply, $text);
            $this->assertStringContainsString('waiting to collect it', $reply, $text);
        }

        $rider = $this->rider('Kashif');
        RunSheets::dispatch($rider, [$parcel->id], null);
        $this->assertStringContainsString('Out for delivery', $this->ask($parcel->tracking_number));
        ParcelDeliveries::fail($parcel->fresh(), 'not_home', null, null);
        $this->assertStringContainsString("Nobody home", $this->ask($parcel->tracking_number));

        // Letters changed since: the old number still answers without them.
        CourierSetting::create(['shop_id' => $this->shop->id, 'tracking_prefix' => 'NEW']);
        $this->assertStringContainsString($parcel->tracking_number, $this->ask($digits));
    }

    public function test_a_stranger_with_the_number_learns_where_it_is_but_not_the_cash_or_who_took_it(): void
    {
        $parcel = $this->book();
        $this->assertStringContainsString('3,000', $this->ask($parcel->tracking_number));
        $this->assertStringNotContainsString('3,000', $this->ask($parcel->tracking_number, self::STRANGER));

        RunSheets::dispatch($this->rider('Kashif'), [$parcel->id], null);
        ParcelDeliveries::deliver($parcel->fresh(), 'Uncle Rashid', UploadedFile::fake()->image('d.jpg'), null, null, byRider: true);
        $this->assertStringContainsString('Uncle Rashid', $this->ask($parcel->tracking_number));
        $stranger = $this->ask($parcel->tracking_number, self::STRANGER);
        $this->assertStringContainsString('Delivered', $stranger);
        $this->assertStringNotContainsString('Rashid', $stranger);
        $this->assertStringNotContainsString('Ayesha', $stranger);
    }

    public function test_anything_else_gets_the_couriers_own_welcome_never_a_shops(): void
    {
        foreach (['hi', 'charger price?', '03001234567'] as $text) {
            $reply = $this->ask($text);
            $this->assertStringContainsString('Send your tracking number', $reply, $text);
            $this->assertStringNotContainsString('products', $reply);
        }

        $this->assertStringContainsString('CI999999999', $reply = $this->ask('CI999999999'));
        $this->assertStringContainsString('check it', $reply);

        // A person has taken over: quiet, except to a tracking number.
        $parcel = $this->book();
        $this->assertStringContainsString('someone from our office', $this->ask('help'));
        $before = count($this->sentBodies());
        $this->ask('are you there');
        $this->assertCount($before, $this->sentBodies());
        $this->assertStringContainsString($parcel->tracking_number, $this->ask($parcel->tracking_number));

        $this->ask('urdu');
        $this->assertStringContainsString('Booking ho gayi hai', $this->ask($parcel->tracking_number));
    }

    public function test_ordering_left_on_never_turns_a_courier_into_a_shop(): void
    {
        $this->shop->update(['whatsapp_ordering_enabled' => true]);
        $this->assertStringContainsString('Send your tracking number', $this->ask('menu'));
    }

    public function test_a_shipper_who_wants_a_code_gets_one_sent_to_the_receiver_and_asked_for_at_the_door(): void
    {
        $this->terms(['otp_required' => true]);
        // They have written to us, so the message can go as plain text.
        $this->ask('hi');
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->book();
        RunSheets::dispatch($rider, [$parcel->id], null);

        $code = $parcel->fresh()->delivery_code;
        $this->assertMatchesRegularExpression('/^\d{4}$/', $code);
        $this->assertStringContainsString($code, $this->last());
        $this->assertNotNull($parcel->fresh()->delivery_code_sent_at);
        $this->assertNotSame($code, \DB::table('consignments')->where('id', $parcel->id)->value('delivery_code'), 'Never stored as it is.');

        $photo = fn () => UploadedFile::fake()->image('d.jpg', 20, 20);
        $wrong = $code === '1111' ? '2222' : '1111';
        $this->actingAs($login);
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'photo' => $photo()])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(route('rider.code', $parcel))->assertUnprocessable();

        for ($try = 2; $try <= ParcelDeliveries::CODE_TRIES; $try++) {
            $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'photo' => $photo(), 'code' => $wrong])->assertUnprocessable();
        }
        // Too many tries: not even the right one, until the office steps in.
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'photo' => $photo(), 'code' => $code])->assertUnprocessable();
        $this->assertSame(Status::OutForDelivery, $parcel->fresh()->status);

        $second = $this->book();
        RunSheets::dispatch($rider, [$second->id], null);
        $this->postJson(route('rider.deliver', $second), ['received_by' => 'Ayesha', 'photo' => $photo(), 'code' => $second->fresh()->delivery_code])->assertOk();
        $this->assertSame([Status::Delivered, null], [$second->fresh()->status, $second->fresh()->delivery_code]);

        // The office sees the code, and may record the delivery without it.
        $this->actingAs($this->owner)->get(route('parcels.show', $parcel))->assertSee($code);
        ParcelDeliveries::deliver($parcel->fresh(), 'Ayesha', null, null, $this->owner->id, byRider: false);
        $this->assertSame(Status::Delivered, $parcel->fresh()->status);
    }

    public function test_only_the_messages_the_courier_chose_go_out(): void
    {
        foreach ([self::RECEIVER, '923001112222'] as $from) {
            $this->ask('hi', $from);
        }

        $rider = $this->rider('Kashif');
        $sent = fn () => collect($this->sentBodies())->map(fn ($body) => $body['to'].': '.($body['text']['body'] ?? ''));
        $before = $sent()->count();
        RunSheets::dispatch($rider, [($quiet = $this->book())->id], null);
        ParcelDeliveries::fail($quiet->fresh(), 'not_home', null, null);
        $this->assertCount($before, $sent());

        Volt::test('courier-setup.index')->set('updates', ['receiver_out', 'shipper_attempted', 'shipper_delivered', 'nonsense'])->call('saveUpdates')->assertHasNoErrors();
        $parcel = $this->book();
        RunSheets::dispatch($rider, [$parcel->id], null);
        $this->assertStringContainsString('Rs 3,000 ready', $sent()->last());
        $this->assertStringStartsWith(self::RECEIVER, $sent()->last());
        ParcelDeliveries::fail($parcel->fresh(), 'refused', null, null);
        $this->assertStringStartsWith('923001112222', $sent()->last());
        $this->assertStringContainsString("Ayesha Khan, Lahore couldn't be delivered", $sent()->last());
        RunSheets::dispatch($rider, [$parcel->id], null);
        ParcelDeliveries::deliver($parcel->fresh(), 'Ayesha', null, null, null, byRider: false);
        $this->assertStringContainsString('was delivered', $sent()->last());
        $this->assertCount($before + 4, $sent());

        // Not without a number to send from.
        $this->connection->update(['status' => ConnectionStatus::Revoked]);
        Volt::test('courier-setup.index')->set('updates', ['receiver_out'])->call('saveUpdates')->assertHasErrors('updates');
    }

    public function test_no_code_unless_the_shipper_asked_and_a_failed_message_never_stops_the_run(): void
    {
        $rider = $this->rider('Kashif');
        $plain = $this->book();
        RunSheets::dispatch($rider, [$plain->id], null);
        $this->assertNull($plain->fresh()->delivery_code);
        $this->assertSame([], $this->sentBodies());

        // Never wrote to us and no template approved: it can't go, the office reads it out.
        $this->terms(['otp_required' => true]);
        $parcel = $this->book();
        RunSheets::dispatch($rider, [$parcel->id], null);
        $this->assertSame([Status::OutForDelivery, null], [$parcel->fresh()->status, $parcel->fresh()->delivery_code_sent_at]);
        $this->assertSame('failed', CustomerNotification::latest('id')->first()->status->value);
        $this->get(route('parcels.show', $parcel))->assertSee('read it to the receiver on the phone');

        // With the template approved it goes out through it, as it is.
        $this->approveTemplates($this->connection);
        $third = $this->book();
        RunSheets::dispatch($rider, [$third->id], null);
        $this->assertStringContainsString($third->fresh()->delivery_code, json_encode($this->sentBodies()));
        $this->assertSame('order_update', CustomerNotification::latest('id')->first()->template_key);
        $this->assertSame(1, WhatsAppContact::where('wa_id', self::RECEIVER)->count());
    }
}
