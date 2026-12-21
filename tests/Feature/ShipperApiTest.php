<?php

namespace Tests\Feature;

use App\Actions\CourierRiders;
use App\Actions\ParcelDeliveries;
use App\Actions\ParcelHubs;
use App\Actions\RunSheets;
use App\Actions\ShipperAccess;
use App\Actions\ShipperAccounts;
use App\Actions\Shipments;
use App\Couriers\CourierException;
use App\Enums\ConnectionStatus;
use App\Enums\CourierKey;
use App\Enums\ShipmentStatus;
use App\Models\Consignment;
use App\Models\CourierConnection;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\ShipperApiToken;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Courier Network N3: shippers book from their own systems, and an online seller on HisabOKitab books with the courier as with any other. */
class ShipperApiTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNetwork();
        $this->key = ShipperAccess::createToken($this->shipper, 'Website');
        ShipperAccounts::save($this->shipper, ['billing' => 'cod', 'branch_id' => $this->multan->id]);
        Auth::guard('web')->logout();
    }

    private function api(string $method, string $path, array $data = [], ?string $key = null)
    {
        return $this->withToken($key ?? $this->key)->json($method, '/api/courier/v1/'.$path, $data);
    }

    /** @return array<string, mixed> */
    private function parcel(string $reference, array $data = []): array
    {
        return $data + ['reference' => $reference, 'receiver_name' => 'Ayesha', 'receiver_phone' => '03001234567', 'receiver_address' => 'House 12', 'city' => 'lahore', 'weight_kg' => 0.5, 'cod_amount' => 2500];
    }

    public function test_every_route_needs_a_key_and_a_bad_one_gets_nothing(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'api/courier/'));
        $this->assertCount(8, $routes);

        foreach ($routes as $route) {
            $this->assertContains('courier.token', $route->gatherMiddleware(), $route->uri());
        }

        $this->json('GET', '/api/courier/v1/me')->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');
        $this->api('GET', 'me', [], 'ship_wrong')->assertStatus(401);
        $this->api('GET', 'me')->assertOk()->assertJsonPath('data.shipper', 'Ali Traders')->assertJsonPath('data.courier', 'City Riders')->assertJsonPath('data.cod.ready', '0.00');
        $this->assertNotNull(ShipperApiToken::sole()->last_used_at);

        // The courier stops, or its plan no longer has it: the key stops too.
        $this->shop->forceFill(['closed_at' => now()])->save();
        $this->api('GET', 'me')->assertStatus(401);
        $this->shop->forceFill(['closed_at' => null, 'business_category' => 'local_courier'])->save();
        $this->api('GET', 'me')->assertStatus(401);
    }

    public function test_many_are_booked_at_once_each_on_its_own_and_never_twice(): void
    {
        $list = ['parcels' => [$this->parcel('W-1'), $this->parcel('W-2', ['city' => 'Lahroe']), $this->parcel('W-3', ['weight_kg' => 'heavy']), $this->parcel('W-4', ['cod_amount' => '']), ['reference' => ['x']], 'junk']];
        $answer = $this->api('POST', 'parcels', $list)->assertOk()->assertJsonPath('meta', ['booked' => 2, 'refused' => 4])->json('data');
        $this->assertSame(['booked', 'refused', 'refused', 'booked', 'refused', 'refused'], array_column($answer, 'result'));
        $this->assertArrayHasKey('city', $answer[1]['errors']);
        $this->assertArrayHasKey('weight_kg', $answer[2]['errors']);

        // On its own rates, from the branch that looks after it, by nobody on the staff.
        $first = Consignment::withoutGlobalScopes()->where('api_reference', 'W-1')->sole();
        $this->assertSame([$this->shipper->id, $this->multan->id, null, '2500.00', $answer[0]['parcel']['tracking_number']], [$first->customer_id, $first->branch_id, $first->user_id, $first->cod_amount, $first->tracking_number]);
        $this->api('POST', 'quote', ['city' => 'Lahore', 'weight_kg' => 0.5, 'cod_amount' => 2500])->assertOk()->assertJsonPath('data.total', $answer[0]['parcel']['charge']);

        // The same list again, as after a timeout.
        $again = $this->api('POST', 'parcels', $list)->assertOk()->json('data');
        $this->assertSame(['already_booked', $first->tracking_number], [$again[0]['result'], $again[0]['parcel']['tracking_number']]);
        $this->assertSame(2, Consignment::withoutGlobalScopes()->count());

        $this->api('POST', 'parcels', ['parcels' => array_fill(0, 101, $this->parcel('W-9'))])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->api('POST', 'parcels', ['parcels' => [$this->parcel('W-8', ['city' => 'Nowhere'])]])->assertStatus(422)->assertJsonPath('data.0.result', 'refused');
        $this->api('POST', 'parcels', [])->assertStatus(422);
    }

    public function test_a_shipper_follows_prints_and_cancels_only_its_own(): void
    {
        $sana = Customer::withoutGlobalScopes()->create(['shop_id' => $this->shop->id, 'name' => 'Sana', 'phone' => '03009998888']);
        $sanasKey = ShipperAccess::createToken($sana, 'Hers');
        $mine = $this->api('POST', 'parcels', ['parcels' => [$this->parcel('W-1')]])->json('data.0.parcel.tracking_number');
        $hers = $this->api('POST', 'parcels', ['parcels' => [$this->parcel('W-1')]], $sanasKey)->assertOk()->json('data.0.parcel.tracking_number');
        $this->assertNotSame($mine, $hers);

        $this->api('GET', 'parcels')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.tracking_number', $mine);
        $this->api('GET', 'parcels?status=nonsense')->assertStatus(422);
        $this->api('GET', 'parcels?updated_since='.urlencode(now()->addHour()->toIso8601String()))->assertOk()->assertJsonCount(0, 'data');
        $this->api('GET', "parcels/{$mine}")->assertOk()->assertJsonPath('data.history.0.status', 'booked');
        $this->assertStringStartsWith('%PDF', $this->api('GET', "parcels/{$mine}/label")->assertOk()->getContent());

        foreach (["parcels/{$hers}", "parcels/{$hers}/label"] as $path) {
            $this->api('GET', $path)->assertNotFound();
        }

        $this->api('POST', "parcels/{$hers}/cancel")->assertNotFound();
        $this->api('POST', "parcels/{$mine}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        // Its reference is free again.
        $new = $this->api('POST', 'parcels', ['parcels' => [$this->parcel('W-1')]])->assertJsonPath('data.0.result', 'booked')->json('data.0.parcel.tracking_number');
        Consignment::withoutGlobalScopes()->where('tracking_number', $new)->update(['status' => 'at_office']);
        $this->api('POST', "parcels/{$new}/cancel")->assertStatus(422);
        $this->api('GET', 'cities')->assertOk()->assertJsonFragment(['Multan']);
    }

    public function test_the_guide_is_public(): void
    {
        $this->get(route('developers.courier-api'))->assertOk()->assertSee('Courier Booking API')->assertSee('already_booked');
    }

    // ── As one of an online seller's couriers ─────────────────────────

    /** An online seller on HisabOKitab, signed in, connected with the key. @return array{0: Shop, 1: CourierConnection} */
    private function seller(): array
    {
        $seller = Shop::create(['name' => 'Online Seller', 'business_category' => 'social_seller', 'couriers_enabled' => true]);
        app(BusinessCategories::class)->applyDefaults($seller);
        $this->actingAs(User::factory()->create(['shop_id' => $seller->id, 'is_owner' => true]));
        Volt::test('settings.couriers')->assertSee('Courier on HisabOKitab')->call('edit', 'hok_courier')->set('fields.token', 'ship_wrong')->call('save')->assertHasErrors('connect')
            ->set('fields.token', $this->key)->call('save')->assertHasNoErrors()->assertSee('City Riders');

        return [$seller, CourierConnection::sole()];
    }

    private function sale(Shop $seller): Sale
    {
        return Sale::forceCreate(['shop_id' => $seller->id, 'total' => 2500, 'subtotal' => 2500]);
    }

    public function test_a_seller_connects_books_follows_and_cancels_as_with_leopards(): void
    {
        [$seller, $connection] = $this->seller();
        $this->assertSame([ConnectionStatus::Connected, 'City Riders'], [$connection->status, $connection->setting('courier_name')]);
        $this->assertArrayHasKey('Lahore', CourierKey::Network->provider()->cities($connection));
        $details = ['name' => 'Ayesha', 'phone' => '0300 1234567', 'address' => 'House 12', 'city' => 'Lahore', 'city_name' => 'Lahore', 'cod' => 2500, 'weight_grams' => 500, 'pieces' => 1, 'description' => 'Shoes'];
        $sale = $this->sale($seller);
        $shipment = Shipments::book($connection, $sale, $details, Auth::id());
        $this->assertSame([CourierKey::Network, 'City Riders', 'City Riders'], [$shipment->courier, $shipment->courier_name, $shipment->courierLabel()]);

        $parcel = Consignment::withoutGlobalScopes()->sole();
        $this->assertSame([$this->shop->id, $this->shipper->id, $shipment->tracking_number, '2500.00', $sale->invoiceNumber()], [$parcel->shop_id, $parcel->customer_id, $parcel->tracking_number, $parcel->cod_amount, $parcel->reference]);
        $this->assertStringStartsWith('%PDF', CourierKey::Network->provider()->label($connection, $shipment)->pdf);

        // The courier delivers it; the seller's list hears of it as it does from Leopards.
        $this->actingAs($this->owner);
        ParcelHubs::arrive($parcel, $this->lahore->id, null);
        RunSheets::dispatch(CourierRiders::save($this->shop, ['name' => 'R', 'login' => CourierRiders::LOGIN_NONE]), [$parcel->id], null);
        $this->actingAs(User::where('shop_id', $seller->id)->sole());
        Shipments::refresh($shipment->fresh());
        $this->assertSame(ShipmentStatus::OutForDelivery, $shipment->fresh()->status);
        $this->actingAs($this->owner);
        ParcelDeliveries::deliver($parcel->fresh(), 'Ayesha', null, null, null, byRider: false);
        $this->actingAs(User::where('shop_id', $seller->id)->sole());
        Shipments::refresh($shipment->fresh());
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);

        // Cancelled here, cancelled there; and what the courier refuses, the seller reads.
        $second = Shipments::book($connection, $this->sale($seller), $details, Auth::id());
        CourierKey::Network->provider()->cancel($connection, $second);
        $this->assertSame('cancelled', Consignment::withoutGlobalScopes()->where('tracking_number', $second->tracking_number)->sole()->status->value);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The courier doesn\'t deliver to');
        Shipments::book($connection, $this->sale($seller), ['city' => 'Atlantis'] + $details, Auth::id());
    }

    public function test_a_key_turned_off_or_for_ones_own_business_connects_nothing(): void
    {
        [, $connection] = $this->seller();
        ShipperApiToken::withoutGlobalScopes()->update(['revoked_at' => now()]);

        try {
            CourierKey::Network->provider()->cities($connection);
            $this->fail('A dead key worked.');
        } catch (CourierException $e) {
            $this->assertStringContainsString('turned off', $e->getMessage());
        }

        $this->actingAs($this->owner);
        $own = new CourierConnection(['courier' => CourierKey::Network]);
        $own->credentials = ['token' => ShipperAccess::createToken($this->shipper, 'Mine')];
        $this->expectException(CourierException::class);
        $this->expectExceptionMessage('your own business');
        CourierKey::Network->provider()->verify($own);
    }
}
