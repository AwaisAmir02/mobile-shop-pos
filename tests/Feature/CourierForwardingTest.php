<?php

namespace Tests\Feature;

use App\Actions\CancelExpense;
use App\Actions\CodDeposits;
use App\Actions\Consignments;
use App\Actions\ParcelDeliveries;
use App\Actions\ParcelForwards;
use App\Actions\RunSheets;
use App\Actions\ShipperPayouts;
use App\Actions\StartLedger;
use App\Actions\UpdateExpense;
use App\Enums\ConnectionStatus;
use App\Enums\ConsignmentStatus as Status;
use App\Enums\CourierKey;
use App\Enums\ShipmentStatus;
use App\Ledger\LedgerPoster;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\ConsignmentForward;
use App\Models\CourierConnection;
use App\Models\Expense;
use App\Models\LedgerOutbox;
use App\Models\Shop;
use App\Models\User;
use App\ReportQueries\LedgerHealthReport;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** Parcels a local courier hands on to PostEx for cities it doesn't reach: booked, followed, returned, and the cash PostEx pays back less its charges. */
class CourierForwardingTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    /** What PostEx answers when asked where a parcel is. */
    private string $theirStatus = 'Booked';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        Cache::flush();
        $this->setUpCourier();
        CourierConnection::create(['shop_id' => $this->shop->id, 'courier' => CourierKey::PostEx, 'credentials' => ['token' => 'T-1'], 'settings' => ['pickup_address_code' => '001'], 'status' => ConnectionStatus::Connected, 'verified_at' => now()]);
        Http::preventStrayRequests();
        Http::fake([
            '*get-operational-city*' => Http::response(['statusCode' => '200', 'dist' => [['operationalCityName' => 'Quetta'], ['operationalCityName' => 'Sukkur']]]),
            '*create-order*' => Http::sequence()->push($this->booked('PX-1'))->push($this->booked('PX-2'))->push($this->booked('PX-3')),
            '*cancel-order*' => Http::response(['statusCode' => '200']),
            '*track-order*' => fn () => Http::response(['statusCode' => '200', 'dist' => ['transactionStatus' => $this->theirStatus]]),
        ]);
    }

    private function booked(string $number): array
    {
        return ['statusCode' => '200', 'dist' => ['trackingNumber' => $number, 'orderStatus' => 'UnBooked']];
    }

    /** A parcel for Quetta, at the office. */
    private function forQuetta(array $data = []): Consignment
    {
        $parcel = $this->book($this->parcelData($data + ['city_id' => $this->city('Quetta')->id]));
        Consignments::receive($parcel, null);

        return $parcel->fresh();
    }

    private function forwarded(array $data = []): Consignment
    {
        if ($this->city('Quetta')->partner_courier === null) {
            ParcelForwards::setPartner($this->city('Quetta'), 'postex', 'Quetta');
        }

        $parcel = $this->forQuetta($data);
        ParcelForwards::send($parcel, $this->owner->id);

        return $parcel->fresh();
    }

    private function deliveredByThem(array $data = []): Consignment
    {
        $parcel = $this->forwarded($data);
        $this->theirStatus = 'Delivered';
        ParcelForwards::refresh($parcel->forward);
        $this->theirStatus = 'Booked';

        return $parcel->fresh();
    }

    private function refused(string $key, \Closure $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return $e->errors()[$key][0];
        }

        $this->fail("Expected {$key} to be refused.");
    }

    public function test_a_city_is_matched_once_and_its_parcels_are_booked_with_the_partner(): void
    {
        $parcel = $this->forQuetta(['weight_kg' => '1.2', 'pieces' => '2', 'contents' => 'Shoes']);
        $this->assertStringContainsString('who delivers in Quetta', $this->refused('parcel', fn () => ParcelForwards::send($parcel, null)));

        $page = Volt::test('parcel-forwards.index')->assertSee($parcel->tracking_number)
            ->call('chooseCity', $this->city('Quetta')->id)->assertSet('partnerCourier', 'postex')->assertSet('partnerCity', 'Quetta')
            ->set('partnerCity', 'Nowhere')->call('saveCity')->assertHasErrors('partnerCity')
            ->set('partnerCity', 'Quetta')->call('saveCity')->assertHasNoErrors()
            ->set('selected', [(string) $parcel->id])->call('send')->assertDontSee($parcel->tracking_number);

        $parcel->refresh();
        $this->assertSame([Status::Forwarded, CourierKey::PostEx, 'PX-1'], [$parcel->status, $parcel->forwarded_to, $parcel->forward->tracking_number]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'create-order') && $request['orderRefNumber'] === $parcel->tracking_number && $request['invoicePayment'] === 3000
            && $request['cityName'] === 'Quetta' && $request['customerPhone'] === '03001234567' && $request['items'] === 2);
        $page->call('show', 'with')->assertSee('PX-1');
        $this->get(route('parcels.show', $parcel))->assertOk()->assertSee('PX-1')->assertSee('With PostEx');

        // Not twice, and not to a rider as well.
        $this->refused('parcel', fn () => ParcelForwards::send($parcel, null));
        $this->assertFalse($parcel->status->canGoOut());
    }

    public function test_two_presses_at_once_book_it_once(): void
    {
        ParcelForwards::setPartner($this->city('Quetta'), 'postex', 'Quetta');
        $parcel = $this->forQuetta();
        Cache::lock('parcel-forward:'.$parcel->id, 60)->get();

        $this->assertStringContainsString('being sent already', $this->refused('parcel', fn () => ParcelForwards::send($parcel, null)));
        $this->assertSame([0, Status::AtOffice], [ConsignmentForward::count(), $parcel->fresh()->status]);
    }

    public function test_when_the_partner_refuses_nothing_changes(): void
    {
        ParcelForwards::setPartner($this->city('Quetta'), 'postex', 'Quetta');
        $parcel = $this->forQuetta();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*create-order*' => Http::response(['statusCode' => '400', 'statusMessage' => 'INVALID CITY'], 400)]);

        $this->refused('parcel', fn () => ParcelForwards::send($parcel, null));
        $this->assertSame([0, Status::AtOffice], [ConsignmentForward::count(), $parcel->fresh()->status]);

        CourierConnection::query()->update(['status' => ConnectionStatus::Revoked->value]);
        $this->assertStringContainsString('isn\'t connected', $this->refused('parcel', fn () => ParcelForwards::send($parcel, null)));
    }

    public function test_the_schedule_closes_a_parcel_they_delivered_and_charges_its_shipper(): void
    {
        $parcel = $this->forwarded();
        $this->theirStatus = 'Out For Delivery';
        $this->artisan('couriers:refresh')->assertSuccessful();
        $this->assertSame([Status::Forwarded, ShipmentStatus::OutForDelivery], [$parcel->fresh()->status, $parcel->forward()->first()->status]);

        $this->theirStatus = 'Delivered';
        $this->artisan('couriers:refresh')->assertSuccessful();
        $parcel->refresh();
        // 250 + 10% fuel + COD fee 30.
        $this->assertSame([Status::Delivered, '305.00', null], [$parcel->status, $parcel->charged_amount, $parcel->courier_rider_id]);

        // Its cash is with PostEx, so there is nothing to pay the shipper from yet.
        $this->assertSame([3000.0, 0], [(float) CodDeposits::owedBy($this->shop->id, CourierKey::PostEx)->sum('cod_amount'), ShipperPayouts::waiting($this->shipper)->count()]);

        // Finished parcels aren't asked about again.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        $this->artisan('couriers:refresh')->assertSuccessful();
    }

    public function test_a_parcel_they_return_is_ours_again_only_once_it_is_here(): void
    {
        $parcel = $this->forwarded();
        $this->theirStatus = 'Returned';
        ParcelForwards::refresh($parcel->forward);
        $this->assertSame(Status::Forwarded, $parcel->fresh()->status);

        ParcelForwards::receiveBack($parcel->fresh(), $this->owner->id);
        $parcel->refresh();
        $this->assertSame([Status::AtOffice, null, 1, null], [$parcel->status, $parcel->forwarded_to, $parcel->attempts, $parcel->charged_amount]);

        // Now one of our riders delivers it: the cash is theirs to hand in, not PostEx's.
        $rider = $this->rider('Kashif');
        RunSheets::dispatch($rider, [$parcel->id], null);
        ParcelDeliveries::deliver($parcel->fresh(), 'Someone', null, null, null, byRider: false);
        $this->assertSame([3000.0, 0], [CodDeposits::heldBy($rider), CodDeposits::owedBy($this->shop->id, CourierKey::PostEx)->count()]);
    }

    public function test_a_booking_can_be_cancelled_until_they_pick_it_up(): void
    {
        $parcel = $this->forwarded();
        ParcelForwards::cancel($parcel->forward, null);
        $this->assertSame([Status::AtOffice, null], [$parcel->fresh()->status, $parcel->fresh()->forward]);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'cancel-order') && $request['trackingNumber'] === 'PX-1');

        ParcelForwards::send($parcel->fresh(), null);
        $this->assertSame('PX-2', $parcel->fresh()->forward->tracking_number);
        $this->theirStatus = 'Out For Delivery';
        ParcelForwards::refresh($parcel->fresh()->forward);
        $this->refused('parcel', fn () => ParcelForwards::cancel($parcel->fresh()->forward, null));
    }

    public function test_what_they_pay_brings_in_the_cod_and_what_they_kept_is_an_expense(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $this->shop = $this->shop->fresh()->ledger_started_at ? $this->shop->fresh() : StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
        $this->actingAs($this->owner->fresh());
        $parcels = [$this->deliveredByThem(), $this->deliveredByThem(['cod_amount' => '2000'])];
        $ids = array_column($parcels, 'id');
        $cash = ['cash', null];
        $this->refused('counted', fn () => CodDeposits::fromPartner($this->shop->id, CourierKey::PostEx, $ids, ['counted' => 5001], $cash, null));
        $this->refused('parcels', fn () => CodDeposits::fromPartner($this->shop->id, CourierKey::Leopards, $ids, ['counted' => 5000], $cash, null));

        Volt::test('cod.index')->assertSee('With partner couriers')->call('openPartner', 'postex')->set('counted', '4400')->assertSee('600.00')->call('takePartner')->assertHasNoErrors();
        $deposit = CodDeposit::sole();
        $expense = Expense::sole();
        $this->assertSame(['5000.00', '4400.00', '0.00', '600.00'], [$deposit->expected, $deposit->counted, $deposit->shortage, $deposit->partner_charges]);
        $this->assertSame(['600.00', $deposit->id], [$expense->amount, $expense->cod_deposit_id]);
        $this->assertSame(4400.0, $this->cash());

        // The shipper is owed all of it.
        $this->assertSame(5000.0, ShipperPayouts::quote($this->shipper, ShipperPayouts::waiting($this->shipper))['cod']);
        $this->assertLedgerAgrees();

        // Their charges only go with the deposit.
        $this->refused('cancelReason', fn () => CancelExpense::handle($expense, null));
        $this->refused('editAmount', fn () => UpdateExpense::handle($expense, 'x', 1, now()->toDateString(), null));
        $this->refused('undoReason', fn () => ParcelDeliveries::undo($parcels[0]->fresh(), 'Mistake', null));
        CodDeposits::cancel($deposit, null);
        $this->assertSame([0.0, 0, 2], [$this->cash(), Expense::where('status', '!=', 'cancelled')->count(), CodDeposits::owedBy($this->shop->id, CourierKey::PostEx)->count()]);
        $this->assertLedgerAgrees();
    }

    private function cash(): float
    {
        return round((float) (new MoneyFlow($this->shop->id))->balances()->filter(fn ($row, $key) => str_starts_with($key, 'cash'))->sum('balance'), 2);
    }

    private function assertLedgerAgrees(): void
    {
        app(LedgerPoster::class)->drain(limit: 100000);
        $this->assertNull(LedgerOutbox::whereNotNull('last_error')->value('last_error'));

        foreach ((new LedgerHealthReport($this->shop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'] ?? 0.0, abs($check['unexplained']), json_encode($check));
        }
    }

    public function test_the_connection_opens_in_settings_and_stays_this_couriers_own(): void
    {
        $this->get(route('settings.index', ['tab' => 'integrations', 'section' => 'couriers']))->assertOk()->assertSee('PostEx');
        $parcel = $this->forwarded();
        $this->get(route('parcel-forwards.index', ['tab' => 'with']))->assertOk()->assertSee('PX-1');

        $other = Shop::create(['name' => 'Other Courier', 'business_category' => 'local_courier']);
        app(\App\Services\BusinessCategories::class)->applyDefaults($other);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
        $this->get(route('parcel-forwards.index'))->assertOk()->assertSee('Deliver in cities your riders don', false)->assertDontSee($parcel->tracking_number);
        $this->get(route('parcel-forwards.label', $parcel))->assertNotFound();

        $shop = Shop::create(['name' => 'Kiryana', 'business_category' => 'kiryana']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
        $this->get(route('parcel-forwards.index'))->assertNotFound();
        $this->get(route('shipper-invoices.index'))->assertNotFound();
        $this->get(route('reports.courier'))->assertNotFound();
    }
}
