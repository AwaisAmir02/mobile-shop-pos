<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\Shipments;
use App\Couriers\Providers\MnpProvider;
use App\Couriers\Providers\TcsProvider;
use App\Couriers\Providers\TraxProvider;
use App\Enums\ConnectionStatus;
use App\Enums\CourierKey;
use App\Enums\ShipmentStatus;
use App\Models\CourierConnection;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * TCS, Trax (Sonic) and M&P booking against faked APIs, shaped like TCS's own
 * API User Guide, the Sonic v2 document and M&P's merchant API. None has been
 * run against a live account; `couriers:try` does that once a shop has one.
 * One fake closure for all three (several Http::fake calls let the first win).
 */
class CourierProvidersTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    /** What each fake courier says when tracked. */
    protected array $status = ['tcs' => 'Arrived at TCS Facility', 'tcs_code' => '', 'trax' => 'Shipment - Booked', 'mnp' => 'Booked'];

    /** @var list<Request> */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->shop = Shop::create(['name' => 'Style Hub', 'couriers_enabled' => true, 'business_category' => 'clothing', 'email' => 'orders@stylehub.pk']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id]);
        $this->actingAs($this->owner);

        $status = &$this->status;
        $sent = &$this->sent;

        Http::fake(function (Request $request) use (&$status, &$sent) {
            $sent[] = $request;
            $url = $request->url();

            return match (true) {
                str_contains($url, 'tcscourier.com') => self::tcs($request, $status),
                str_contains($url, 'sonic.pk') => self::trax($request, $status),
                str_contains($url, 'mnpcourier.com') => self::mnp($request, $status),
                default => Http::response('unexpected host', 500),
            };
        });
    }

    protected static function tcs(Request $request, array $status)
    {
        $url = $request->url();
        $data = $request->data();

        if (str_contains($url, 'auth/api/auth')) {
            return ($data['clientid'] ?? null) === '205659575'
                ? Http::response(['result' => ['accessToken' => 'bearer-1', 'expiry' => now()->addDay()->toIso8601String()], 'status' => true, 'code' => '0200'])
                : Http::response(['result' => null, 'status' => false, 'code' => '401'], 401);
        }

        if (($request->header('Authorization')[0] ?? null) !== 'Bearer bearer-1') {
            return Http::response(['code' => 401, 'message' => 'Invalid Bearer token. Mismatch configuration.', 'status' => 'UnAuthorized'], 401);
        }

        if (str_contains($url, 'authentication/token')) {
            return ($data['username'] ?? null) === 'stylehub'
                ? Http::response(['accesstoken' => 'access-1', 'expiry' => now()->addDay()->toIso8601String(), 'message' => 'success'])
                : Http::response(['result' => null, 'status' => false, 'code' => '401'], 401);
        }

        return match (true) {
            str_contains($url, 'costcenterinquiry') => Http::response(['detail' => [
                ['costcentercode' => '001 - LHR', 'costcentercity' => 'LAHORE', 'costcentername' => 'Style Hub LHR', 'phoneno' => '03447274889',
                    'pickupaddress' => ' Shop 4, Main Market ,', 'returnaddress' => 'Shop 4', 'printonlabel' => 'Y'],
            ], 'message' => 'success']),
            str_contains($url, 'citylistbycountry') => Http::response(['message' => 'SUCCESS',
                'data' => [['citycode' => 'LHE', 'cityname' => 'LAHORE'], ['citycode' => 'KHI', 'cityname' => 'KARACHI']]]),
            str_contains($url, 'booking/create') => ($data['accesstoken'] ?? null) === 'access-1'
                ? Http::response(['response' => 'SUCCESS', 'consignmentNo' => '99210301520', 'code' => '200', 'status' => true, 'message' => 'success'])
                : Http::response(['error' => [['accesstoken' => 'invalid']], 'message' => 'Summary of error'], 400),
            str_contains($url, 'GetDynamicTrackDetail') => Http::response([
                'shipmentinfo' => [['consignmentno' => '99210301520']],
                'deliveryinfo' => [['consignmentno' => '99210301520', 'status' => $status['tcs'], 'code' => $status['tcs_code']]],
                'checkpoints' => [
                    ['datetime' => 'Thursday Oct 17, 2024 09:35', 'recievedby' => null, 'status' => $status['tcs']],
                    ['datetime' => 'Monday Oct 14, 2024 23:19', 'recievedby' => 'LAHORE', 'status' => 'Shipment Booked'],
                ],
                'message' => 'SUCCESS',
            ]),
            str_contains($url, 'print/label') => Http::response('%PDF-1.4 tcs label', 200, ['Content-Type' => 'application/pdf']),
            str_contains($url, 'booking/cancel') => Http::response(['message' => 'SUCCESS', 'traceid' => 'x']),
            default => Http::response(['message' => 'unknown'], 404),
        };
    }

    protected static function trax(Request $request, array $status)
    {
        $url = $request->url();

        if (($request->header('Authorization')[0] ?? null) !== 'trax-key') {
            return Http::response(['status' => 1, 'message' => 'Unauthorized'], 401);
        }

        return match (true) {
            str_contains($url, 'pickup_addresses') => Http::response(['status' => 0, 'pickup_addresses' => [
                ['id' => 123, 'person_of_contact' => 'Usman', 'address' => 'Shop 4, Main Market', 'city' => ['id' => 202, 'name' => 'Lahore']],
            ]]),
            str_contains($url, 'api/cities') => Http::response(['status' => 0, 'cities' => [['id' => 202, 'name' => 'Lahore'], ['id' => 1, 'name' => 'Karachi']]]),
            str_contains($url, 'shipment/book') => Http::response(['status' => 0, 'message' => 'Shipment booked', 'tracking number' => '101101987654']),
            str_contains($url, 'shipment/track') => Http::response(['status' => 0, 'details' => ['tracking_history' => [
                ['status' => $status['trax'], 'status_reason' => null, 'timestamp' => 1766400000],
                ['status' => 'Shipment - Booked', 'status_reason' => null, 'timestamp' => 1766300000],
            ]]]),
            str_contains($url, 'air_waybill') => Http::response('%PDF-1.4 trax label', 200, ['Content-Type' => 'application/pdf']),
            str_contains($url, 'shipment/cancel') => Http::response(['status' => 0, 'message' => 'Cancelled']),
            default => Http::response(['status' => 1, 'message' => 'unknown'], 404),
        };
    }

    protected static function mnp(Request $request, array $status)
    {
        $url = $request->url();
        $data = $request->data();

        if (($data['username'] ?? null) !== 'stylehub' || ($data['password'] ?? null) !== 'mnp-pass') {
            return Http::response([['isSuccess' => 'false', 'message' => 'Invalid username or password']]);
        }

        return match (true) {
            str_contains($url, 'Get_Cities') => Http::response([['isSuccess' => 'true', 'message' => 'OK', 'City' => [['id' => '1', 'Name' => 'LAHORE'], ['id' => '2', 'Name' => 'KARACHI']]]]),
            str_contains($url, 'InsertBookingData') => Http::response([['isSuccess' => 'true', 'message' => 'Booking successful', 'orderReferenceId' => '5051234567']]),
            str_contains($url, 'Consignment_Tracking') => Http::response([['isSuccess' => 'true', 'message' => 'OK', 'tracking_Details' => [[
                'Consignment' => '5051234567', 'CNStatus' => $status['mnp'],
                'Details' => [['DateTime' => '2026-12-20 10:00', 'Status' => 'Booked', 'Location' => 'Lahore'],
                    ['DateTime' => '2026-12-21 10:00', 'Status' => $status['mnp'], 'Location' => 'Karachi']],
            ]]]]),
            str_contains($url, 'VoidConsignment') => Http::response([['isSuccess' => 'true', 'message' => 'Voided']]),
            default => Http::response([['isSuccess' => 'false', 'message' => 'unknown']], 404),
        };
    }

    protected function connect(CourierKey $courier, array $credentials, array $settings = []): CourierConnection
    {
        return CourierConnection::create(['shop_id' => $this->shop->id, 'courier' => $courier, 'credentials' => $credentials, 'settings' => $settings,
            'status' => ConnectionStatus::Connected, 'verified_at' => now()]);
    }

    protected function tcsConnection(): CourierConnection
    {
        return $this->connect(CourierKey::Tcs, $this->tcsCredentials(), (new TcsProvider)->verify(new CourierConnection(['courier' => CourierKey::Tcs, 'credentials' => $this->tcsCredentials()]))
            + ['pickup_address_code' => '001 - LHR']);
    }

    protected function tcsCredentials(): array
    {
        return ['client_id' => '205659575', 'client_secret' => 'secret', 'username' => 'stylehub', 'password' => 'pass', 'account_no' => '04011K1', 'environment' => 'live'];
    }

    protected function sale(float $price = 3500): Sale
    {
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha Khan', 'phone' => '+923214445556', 'address' => 'House 12, Street 4, Model Town']);
        $product = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Lawn Suit', 'price' => $price, 'stock_quantity' => 3, 'details' => []]);

        return CreateSale::handle([['product_id' => $product->id, 'quantity' => 1, 'discount' => 0, 'custom_price' => null]], 0, $customer->id, $this->owner->id, now()->toDateString(), 0);
    }

    protected function book(CourierConnection $connection, Sale $sale, string $city, string $cityName): Shipment
    {
        return Shipments::book($connection, $sale, ['name' => 'Ayesha Khan', 'phone' => '0321 4445556', 'address' => 'House 12, Street 4, Model Town', 'city' => $city,
            'city_name' => $cityName, 'cod' => 3500, 'weight_grams' => 700, 'pieces' => 1, 'description' => 'Lawn Suit', 'instructions' => 'Call before'], $this->owner->id);
    }

    protected function sentTo(string $part): Request
    {
        return collect($this->sent)->last(fn (Request $r) => str_contains($r->url(), $part)) ?? $this->fail('Nothing sent to '.$part);
    }

    // ── Connecting ──────────────────────────────────────────────────────

    public function test_all_three_are_connectable_and_the_shop_connects_tcs_after_it_is_checked(): void
    {
        $this->assertTrue(CourierKey::Tcs->isAvailable() && CourierKey::Trax->isAvailable() && CourierKey::MnP->isAvailable());

        Livewire::test('settings.couriers')->call('edit', 'tcs')
            ->assertSee('Client ID')->assertSee('TCS Account No.')
            ->set('fields.client_id', 'wrong')->set('fields.client_secret', 'secret')->set('fields.username', 'stylehub')->set('fields.password', 'pass')
            ->set('fields.account_no', '04011K1')->call('save')
            ->assertHasErrors(['connect'])->assertSee('TCS didn&#039;t accept the Client ID and Secret', false);

        Livewire::test('settings.couriers')->call('edit', 'tcs')
            ->set('fields.client_id', '205659575')->set('fields.client_secret', 'secret')->set('fields.username', 'stylehub')->set('fields.password', 'pass')
            ->set('fields.account_no', '04011K1')->set('fields.environment', 'uat')->call('save')->assertHasNoErrors()
            ->assertSee('Style Hub LHR, Shop 4, Main Market, LAHORE');

        $connection = CourierConnection::sole();
        $this->assertSame('001 - LHR', $connection->setting('pickup_address_code'));
        $this->assertStringContainsString('devconnect.tcscourier.com', $this->sentTo('costcenterinquiry')->url());
    }

    public function test_trax_and_mnp_connect_with_their_own_credentials(): void
    {
        Livewire::test('settings.couriers')->call('edit', 'trax')->set('fields.api_key', 'bad')->call('save')->assertHasErrors(['connect']);
        Livewire::test('settings.couriers')->call('edit', 'trax')->set('fields.api_key', 'trax-key')->set('fields.shipping_mode', '2')->call('save')
            ->assertHasNoErrors()->assertSee('Usman, Shop 4, Main Market, Lahore');

        Livewire::test('settings.couriers')->call('edit', 'mnp')->set('fields.username', 'stylehub')->set('fields.password', 'nope')
            ->set('fields.account_no', 'A1')->set('fields.location_id', 'L9')->call('save')
            ->assertHasErrors(['connect'])->assertSee('M&amp;P said: Invalid username or password', false);
        Livewire::test('settings.couriers')->call('edit', 'mnp')->set('fields.username', 'stylehub')->set('fields.password', 'mnp-pass')
            ->set('fields.account_no', 'A1')->set('fields.location_id', 'L9')->call('save')->assertHasNoErrors();

        $this->assertSame(['mnp', 'trax'], CourierConnection::orderBy('courier')->get()->map(fn ($c) => $c->courier->value)->all());
        $this->assertSame('123', CourierConnection::where('courier', 'trax')->sole()->setting('pickup_address_code'));
    }

    // ── Booking ─────────────────────────────────────────────────────────

    public function test_tcs_books_from_the_cost_centre_with_both_tokens_and_serves_its_label(): void
    {
        $connection = $this->tcsConnection();
        $this->assertSame(['KHI' => 'Karachi', 'LHE' => 'Lahore'], (new TcsProvider)->cities($connection));

        $shipment = $this->book($connection, $this->sale(), 'LHE', 'Lahore');

        $this->assertSame('99210301520', $shipment->tracking_number);
        $create = $this->sentTo('booking/create');
        $this->assertSame('Bearer bearer-1', $create->header('Authorization')[0]);
        $this->assertSame('access-1', $create['accesstoken']);
        $this->assertSame(['04011K1', 'Style Hub LHR', 'LAHORE', '03447274889'],
            [$create['shipperinfo']['tcsaccount'], $create['shipperinfo']['shippername'], $create['shipperinfo']['cityname'], $create['shipperinfo']['mobile']]);
        $this->assertSame(['LHE', 'Lahore', '03214445556'], [$create['consigneeinfo']['citycode'], $create['consigneeinfo']['cityname'], $create['consigneeinfo']['mobile']]);
        $this->assertSame(['001 - LHR', 'O', 3500, 0.7, 1, false], [$create['shipmentinfo']['costcentercode'], $create['shipmentinfo']['servicecode'],
            $create['shipmentinfo']['codamount'], $create['shipmentinfo']['weightinkg'], $create['shipmentinfo']['pieces'], $create['shipmentinfo']['fragile']]);
        $this->assertSame($shipment->reference, $create['shipmentinfo']['referenceno']);

        $response = $this->get(route('shipments.label', $shipment))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());

        // Tokens are fetched once and reused until TCS says they end.
        $this->assertCount(1, collect($this->sent)->filter(fn (Request $r) => str_contains($r->url(), 'auth/api/auth')));
    }

    public function test_trax_books_with_its_appendix_ids_and_serves_its_airway_bill(): void
    {
        $connection = $this->connect(CourierKey::Trax, ['api_key' => 'trax-key', 'shipping_mode' => '2'], ['pickup_address_code' => '123']);

        $shipment = $this->book($connection, $this->sale(), '202', 'Lahore');

        $this->assertSame('101101987654', $shipment->tracking_number);
        $book = $this->sentTo('shipment/book');
        $this->assertSame('trax-key', $book->header('Authorization')[0]);
        $this->assertSame([123, 202, 2, 3500, 1, 1, 0.7, 'orders@stylehub.pk'], [$book['pickup_address_id'], $book['consignee_city_id'], $book['shipping_mode_id'],
            $book['amount'], $book['payment_mode_id'], $book['service_type_id'], $book['estimated_weight'], $book['consignee_email_address']]);
        $this->assertSame(now('Asia/Karachi')->toDateString(), $book['pickup_date']);

        $this->get(route('shipments.label', $shipment))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('type=1', $this->sentTo('air_waybill')->url());
    }

    public function test_mnp_books_by_city_name_and_points_to_its_portal_for_the_label(): void
    {
        $connection = $this->connect(CourierKey::MnP, ['username' => 'stylehub', 'password' => 'mnp-pass', 'account_no' => 'A1', 'location_id' => 'L9']);
        $this->assertSame(['KARACHI' => 'Karachi', 'LAHORE' => 'Lahore'], (new MnpProvider)->cities($connection));

        $shipment = $this->book($connection, $this->sale(), 'LAHORE', 'Lahore');

        $this->assertSame('5051234567', $shipment->tracking_number);
        $book = $this->sentTo('InsertBookingData');
        $this->assertSame(['LAHORE', 3500, 'L9', 'A1', '03214445556', $shipment->reference], [$book['destinationCityName'], $book['codAmount'], $book['locationID'],
            $book['AccountNo'], $book['consigneeMobNo'], $book['custRefNo']]);

        $this->get(route('shipments.label', $shipment))->assertRedirect(route('shipments.index'))
            ->assertSessionHas('label_error', fn ($message) => str_contains($message, 'M&P portal'));
    }

    // ── Status and cancelling ───────────────────────────────────────────

    public function test_tracking_moves_each_parcel_on_and_the_scheduled_refresh_includes_them(): void
    {
        $sale = $this->sale();
        $tcs = $this->book($this->tcsConnection(), $sale, 'LHE', 'Lahore');
        $trax = $this->book($this->connect(CourierKey::Trax, ['api_key' => 'trax-key'], ['pickup_address_code' => '123']), $this->sale(), '202', 'Lahore');
        $mnp = $this->book($this->connect(CourierKey::MnP, ['username' => 'stylehub', 'password' => 'mnp-pass', 'account_no' => 'A1', 'location_id' => 'L9']), $this->sale(), 'LAHORE', 'Lahore');

        $this->artisan('couriers:refresh')->assertSuccessful();
        $this->assertSame([ShipmentStatus::InTransit, ShipmentStatus::Booked, ShipmentStatus::Booked], [$tcs->fresh()->status, $trax->fresh()->status, $mnp->fresh()->status]);
        $this->assertSame('Shipment Booked', $tcs->fresh()->events[0]['status']);

        $this->status = ['tcs' => 'Delivered', 'tcs_code' => 'OK', 'trax' => 'Out for Delivery', 'mnp' => 'Delivered'];
        $this->artisan('couriers:refresh')->assertSuccessful();

        $this->assertSame([ShipmentStatus::Delivered, ShipmentStatus::OutForDelivery, ShipmentStatus::Delivered], [$tcs->fresh()->status, $trax->fresh()->status, $mnp->fresh()->status]);
        $this->assertNotNull($tcs->fresh()->delivered_at);
    }

    public function test_an_unpicked_parcel_cancels_at_each_courier(): void
    {
        $tcs = $this->book($this->tcsConnection(), $this->sale(), 'LHE', 'Lahore');
        $trax = $this->book($this->connect(CourierKey::Trax, ['api_key' => 'trax-key'], ['pickup_address_code' => '123']), $this->sale(), '202', 'Lahore');
        $mnp = $this->book($this->connect(CourierKey::MnP, ['username' => 'stylehub', 'password' => 'mnp-pass', 'account_no' => 'A1', 'location_id' => 'L9']), $this->sale(), 'LAHORE', 'Lahore');

        foreach ([$tcs, $trax, $mnp] as $shipment) {
            Shipments::cancel($shipment);
            $this->assertSame(ShipmentStatus::Cancelled, $shipment->fresh()->status);
        }

        $this->assertSame('99210301520', $this->sentTo('booking/cancel')['consignmentNumber']);
        $this->assertSame('101101987654', $this->sentTo('shipment/cancel')['tracking_number']);
        $this->assertSame(['5051234567'], $this->sentTo('VoidConsignment')['consignmentNumberList']);
    }

    /** @return array<string, array{class-string, string, string, string}> */
    public static function words(): array
    {
        return [
            'tcs booked' => [TcsProvider::class, 'Shipment Booked', '', 'booked'],
            'tcs facility' => [TcsProvider::class, 'Arrived at TCS Facility', '', 'in_transit'],
            'tcs out' => [TcsProvider::class, 'Out For Delivery', '', 'out_for_delivery'],
            'tcs delivered code' => [TcsProvider::class, 'Shipment Delivered', 'OK', 'delivered'],
            'tcs return to origin' => [TcsProvider::class, 'Return To Origin', 'RO', 'returning'],
            'tcs returned' => [TcsProvider::class, 'Returned to Shipper', 'RO', 'returned'],
            'trax booked' => [TraxProvider::class, 'Shipment - Booked', '', 'booked'],
            'trax arrived' => [TraxProvider::class, 'Shipment - Arrived at Origin', '', 'in_transit'],
            'trax delivered' => [TraxProvider::class, 'Shipment - Delivered', '', 'delivered'],
            'trax returning' => [TraxProvider::class, 'Return - In Transit', '', 'returning'],
            'trax returned' => [TraxProvider::class, 'Return - Delivered to Shipper', '', 'returned'],
            'trax cancelled' => [TraxProvider::class, 'Shipment - Cancelled', '', 'cancelled'],
            'mnp undelivered' => [MnpProvider::class, 'Undelivered - Consignee not available', '', 'in_transit'],
            'mnp rto' => [MnpProvider::class, 'RTO In Process', '', 'returning'],
            'mnp void' => [MnpProvider::class, 'Void', '', 'cancelled'],
        ];
    }

    #[DataProvider('words')]
    public function test_couriers_words_map_onto_our_statuses(string $provider, string $words, string $code, string $status): void
    {
        $mapped = $provider === TcsProvider::class ? TcsProvider::mapStatus($words, $code) : $provider::mapStatus($words);

        $this->assertSame($status, $mapped->value);
    }
}
