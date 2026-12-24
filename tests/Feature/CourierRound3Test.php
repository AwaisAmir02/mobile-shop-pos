<?php

namespace Tests\Feature;

use App\Actions\Consignments;
use App\Actions\ParcelDeliveries;
use App\Actions\Pickups;
use App\Actions\ReversePickups;
use App\Actions\RunSheets;
use App\Enums\ConsignmentStatus as Status;
use App\Enums\PickupStatus;
use App\Models\Consignment;
use App\Models\CustomerNotification;
use App\Models\Pickup;
use App\Support\BatchExpiry;
use App\Support\ReceiverRisk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** Courier delivery codes by SMS, codes standing in for the photo, reverse pickups and risky receivers. */
class CourierRound3Test extends TestCase
{
    use RefreshDatabase, RunsCourier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        Storage::fake('local');
        $this->setUpCourier();
    }

    private function smsOn(int $cap = 10): void
    {
        config([
            'reminders.sms.enabled' => true, 'reminders.sms.monthly_cap_per_shop' => $cap,
            'verification.plivo.auth_id' => 'MA123', 'verification.plivo.auth_token' => 'tok', 'verification.plivo.sender' => 'HISABKITAB',
        ]);
        Http::fake(['*' => Http::response(['message_uuid' => ['uuid-1'], 'api_id' => 'x'], 202)]);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('d.jpg', 20, 20);
    }

    public function test_without_whatsapp_the_code_goes_by_sms_where_it_is_switched_on(): void
    {
        // Nothing to send it with: the shipper's terms can't ask for a code.
        $this->expectValidation(fn () => $this->terms(['otp_required' => true]), 'otp_required');

        $this->smsOn();
        $this->terms(['otp_required' => true]);
        $parcel = $this->book();
        RunSheets::dispatch($this->rider('Kashif'), [$parcel->id], null);

        $parcel->refresh();
        $sms = CustomerNotification::withoutGlobalScopes()->where('notifiable_id', $parcel->id)->where('delivery_mode', 'sms')->sole();
        $this->assertSame('sent', $sms->status->value);
        $this->assertStringContainsString('Code '.$parcel->delivery_code, $sms->body);
        $this->assertNotNull($parcel->delivery_code_sent_at);
        $this->get(route('parcels.show', $parcel))->assertSee('Sent to their phone');
    }

    public function test_a_shipper_can_let_the_code_stand_in_for_the_photo(): void
    {
        $this->smsOn();
        // Without codes, "no photo" means nothing.
        $this->terms(['otp_required' => false, 'code_replaces_photo' => true]);
        $this->assertFalse($this->book()->code_replaces_photo);

        $this->terms(['otp_required' => true, 'code_replaces_photo' => true]);
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->book();
        $this->assertTrue($parcel->code_replaces_photo);
        RunSheets::dispatch($rider, [$parcel->id], null);
        $code = $parcel->fresh()->delivery_code;

        $this->actingAs($login);
        $this->get(route('rider.home'))->assertSee('The code is enough here. A photo is optional.');
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'code' => $code])->assertOk();
        $this->assertSame(Status::Delivered, $parcel->fresh()->status);

        // A shipper who asks for the code and the photo still gets both.
        $this->actingAs($this->owner);
        $this->terms(['otp_required' => true, 'code_replaces_photo' => false]);
        $both = $this->book();
        RunSheets::dispatch($rider, [$both->id], null);
        $this->actingAs($login);
        $this->postJson(route('rider.deliver', $both), ['received_by' => 'Ayesha', 'code' => $both->fresh()->delivery_code])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->postJson(route('rider.deliver', $both), ['received_by' => 'Ayesha', 'code' => $both->fresh()->delivery_code, 'photo' => $this->photo()])->assertOk();
    }

    public function test_the_booking_can_ask_for_a_code_on_one_parcel(): void
    {
        $this->terms(['otp_required' => false]);
        $this->expectValidation(fn () => $this->book(['otp_required' => true]), 'otp_required');
        $this->assertFalse($this->book(['otp_required' => null])->otp_required);

        $this->smsOn();
        $this->assertTrue($this->book(['otp_required' => true])->otp_required);
        $this->terms(['otp_required' => true]);
        $this->assertFalse($this->book(['otp_required' => false])->otp_required);
        $this->assertTrue($this->book()->otp_required);

        // The form starts from the shipper's terms and books what is ticked.
        Volt::test('parcels.form')->set('form.customer_id', (string) $this->shipper->id)->assertSet('askCode', true)
            ->set('askCode', false)
            ->set('form.receiver_name', 'Sana')->set('form.receiver_phone', '03214445566')->set('form.receiver_address', 'Flat 3, Model Town')
            ->set('form.city_id', (string) $this->city()->id)->set('form.weight_kg', '1')
            ->call('save')->assertHasNoErrors();
        $this->assertFalse(Consignment::where('receiver_name', 'Sana')->sole()->otp_required);
    }

    public function test_a_reverse_pickup_collects_from_the_buyer_and_delivers_to_the_shipper(): void
    {
        $this->terms(['pickup_address' => 'Shop 4, Hall Road']);
        $normal = $this->book();
        $rider = $this->rider('Kashif');

        $this->expectValidation(fn () => ReversePickups::book($this->shop, ['customer_id' => $this->shipper->id], $this->owner->id), 'buyer_phone');

        Volt::test('pickups.reverse')->call('open')
            ->set('form.customer_id', (string) $this->shipper->id)->assertSet('form.deliver_to', 'Shop 4, Hall Road')
            ->set('form.buyer_name', 'Hina')->set('form.buyer_phone', '03335556677')->set('form.buyer_address', 'House 9, Johar Town')
            ->set('form.city_id', (string) $this->city()->id)->set('form.weight_kg', '0.5')->set('form.courier_rider_id', (string) $rider->id)
            ->call('save')->assertHasNoErrors()->assertRedirect();

        $parcel = Consignment::where('is_reverse', true)->sole();
        $this->assertSame(['Hina', 'Ali Traders', 'Shop 4, Hall Road', 0.0], [$parcel->sender_name, $parcel->receiver_name, $parcel->receiver_address, (float) $parcel->cod_amount]);
        $pickup = ReversePickups::pickupFor($parcel);
        $this->assertSame(['House 9, Johar Town', $rider->id, BatchExpiry::today()], [$pickup->address, $pickup->courier_rider_id, $pickup->pickup_date->toDateString()]);

        // Each pickup takes only its own parcels: the reverse one, or the shipper's ordinary ones.
        $this->assertSame([$parcel->id], Pickups::ready($pickup)->pluck('id')->all());
        $ordinary = Pickups::save($this->shop, ['customer_id' => $this->shipper->id, 'pickup_date' => BatchExpiry::today(), 'address' => 'Shop 4, Hall Road'], $this->owner->id);
        $this->assertSame([$normal->id], Pickups::ready($ordinary)->pluck('id')->all());
        $this->get(route('pickups.index'))->assertSee('Reverse')->assertSee('Reverse Pickup');

        Pickups::collect($pickup, 1, [$normal->id], $this->owner->id);
        $this->assertSame([Status::PickedUp, Status::Booked], [$parcel->fresh()->status, $normal->fresh()->status]);

        RunSheets::dispatch($rider, [$parcel->id], null);
        ParcelDeliveries::deliver($parcel->fresh(), 'Ali', null, null, $this->owner->id, byRider: false);
        $parcel->refresh();
        $this->assertSame(Status::Delivered, $parcel->status);
        $this->assertSame(round($parcel->deliveredCharge(), 2), round((float) $parcel->charged_amount, 2));
        $this->assertGreaterThan(0, (float) $parcel->charged_amount);
        $this->get(route('parcels.show', $parcel))->assertSee('Reverse pickup: back to the shipper');
    }

    public function test_cancelling_a_reverse_parcel_cancels_its_pickup(): void
    {
        $parcel = ReversePickups::book($this->shop, [
            'customer_id' => $this->shipper->id, 'buyer_name' => 'Hina', 'buyer_phone' => '03335556677', 'buyer_address' => 'House 9, Johar Town',
            'deliver_to' => 'Shop 4, Hall Road', 'city_id' => $this->city()->id, 'weight_kg' => '0.5', 'pickup_date' => BatchExpiry::today(),
        ], $this->owner->id);

        Consignments::cancel($parcel, $this->owner->id, 'Buyer kept it');

        $this->assertSame(PickupStatus::Cancelled, Pickup::where('consignment_id', $parcel->id)->sole()->status);
    }

    public function test_receivers_who_refused_or_sent_parcels_back_are_flagged_by_phone_or_address(): void
    {
        $rider = $this->rider('Kashif');
        $first = $this->book();
        RunSheets::dispatch($rider, [$first->id], null);
        ParcelDeliveries::fail($first->fresh(), 'not_home', null, null);
        $this->assertSame(0, $first->fresh()->refusals);
        $this->assertNull(ReceiverRisk::check($this->shop->id, '0300 1234567', null, null));

        RunSheets::dispatch($rider, [$first->id], null);
        ParcelDeliveries::fail($first->fresh(), 'refused', null, null);
        $this->assertSame([1, 2], [$first->fresh()->refusals, $first->fresh()->attempts]);

        // Same number written another way, or a different number at the same address.
        $risk = ReceiverRisk::check($this->shop->id, '+92 300 1234567', null, null);
        $this->assertSame([0, 1, true, false], [$risk['returned'], $risk['refused'], $risk['phone'], $risk['address']]);
        $risk = ReceiverRisk::check($this->shop->id, '03219998888', 'house 12 gulberg', 'Lahore');
        $this->assertSame([false, true], [$risk['phone'], $risk['address']]);
        $this->assertNull(ReceiverRisk::check($this->shop->id, '03219998888', 'House 14, Gulberg', 'Lahore'));

        $next = $this->book(['receiver_phone' => '03219998888']);
        $this->assertArrayHasKey($next->id, ReceiverRisk::forParcels($this->shop->id, [$next]));
        $this->assertSame([], ReceiverRisk::forParcels($this->shop->id, [$this->book(['receiver_phone' => '03450001111', 'receiver_address' => 'Plot 7, DHA Phase 5'])]));
        $this->get(route('parcels.index'))->assertSee('Risky: 1 refused at the door');
        $this->get(route('parcels.show', $next))->assertSee('Risky receiver');

        Volt::test('parcels.form')->set('form.customer_id', (string) $this->shipper->id)->set('form.receiver_phone', '03001234567')->assertSee('Risky receiver');
    }

    public function test_a_reverse_parcel_never_makes_the_shipper_a_risky_receiver(): void
    {
        $parcel = ReversePickups::book($this->shop, [
            'customer_id' => $this->shipper->id, 'buyer_name' => 'Hina', 'buyer_phone' => '03335556677', 'buyer_address' => 'House 9, Johar Town',
            'deliver_to' => 'Shop 4, Hall Road', 'city_id' => $this->city()->id, 'weight_kg' => '0.5', 'pickup_date' => BatchExpiry::today(),
        ], $this->owner->id);
        RunSheets::dispatch($this->rider('Kashif'), [$parcel->id], null);
        ParcelDeliveries::fail($parcel->fresh(), 'refused', null, null);

        $this->assertNull(ReceiverRisk::check($this->shop->id, $this->shipper->phone, null, null));
    }

    private function expectValidation(callable $call, string $key): void
    {
        try {
            $call();
            $this->fail('Expected a validation error on '.$key.'.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }
}
