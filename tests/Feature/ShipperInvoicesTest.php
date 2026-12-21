<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CodDeposits;
use App\Actions\Consignments;
use App\Actions\ParcelDeliveries;
use App\Actions\RunSheets;
use App\Actions\ShipperInvoices;
use App\Actions\ShipperPayouts;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\Sale;
use App\ReportQueries\CourierReport;
use App\Services\ShipperStatementPdfService;
use App\Support\BatchExpiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** Shippers billed by the month, and the courier's own report of what was delivered, returned, collected and charged. */
class ShipperInvoicesTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    private CourierRider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpCourier();
        $this->rider = $this->rider('Kashif');
    }

    private function delivered(array $data = []): Consignment
    {
        $parcel = $this->book($this->parcelData($data));
        RunSheets::dispatch($this->rider, [$parcel->id], null);

        return ParcelDeliveries::deliver($parcel->fresh(), 'Someone', null, null, null, byRider: false);
    }

    private function returned(array $data = []): Consignment
    {
        $parcel = $this->book($this->parcelData($data));
        Consignments::receive($parcel, null);

        return ParcelDeliveries::handBack(ParcelDeliveries::sendBack($parcel->fresh(), null, null), 'Ali', null);
    }

    private function refused(\Closure $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected it to be refused.');
    }

    public function test_a_monthly_shipper_gets_one_bill_for_every_charge_up_to_the_date(): void
    {
        $this->terms(['billing' => 'monthly']);
        // 150 + 10% + COD fee 30 = 195; a return at half of 165 = 82.50.
        [$one, $two] = [$this->delivered(), $this->returned()];
        $this->travel(1)->days();
        $later = $this->delivered();

        $sale = ShipperInvoices::create($this->shipper, now()->subDay()->toDateString(), $this->owner->id);
        $this->assertSame(['277.50', 277.5, BatchExpiry::today()], [$sale->total, $sale->amountDue(), $sale->created_at->toDateString()]);
        $this->assertSame([$sale->id, $sale->id, null], [$one->fresh()->sale_id, $two->fresh()->sale_id, $later->fresh()->sale_id]);
        $this->assertSame(277.5, round($this->shipper->fresh()->sales()->get()->sum(fn (Sale $sale) => $sale->amountDue()), 2));

        // Not billed twice, and the statement lists each parcel.
        $this->assertStringContainsString('nothing to bill', $this->refused(fn () => ShipperInvoices::create($this->shipper, now()->subDay()->toDateString(), null)));
        $this->assertStringStartsWith('%PDF', app(ShipperStatementPdfService::class)->render($sale->fresh()));
        $this->get(route('shipper-invoices.statement', $sale))->assertOk();
        $this->get(route('sales.show', $sale))->assertOk();

        // Cancelled, its parcels wait to be billed again.
        CancelSale::handle($sale, null, 'Wrong');
        $this->assertSame(3, ShipperInvoices::unbilled($this->shop->id, BatchExpiry::today())->count());
    }

    public function test_a_shipper_charged_out_of_cod_is_only_invoiced_for_what_no_payout_covers(): void
    {
        $cod = $this->delivered();
        $return = $this->returned();
        $this->assertSame([$return->id], ShipperInvoices::unbilled($this->shop->id, BatchExpiry::today())->pluck('id')->all());

        $sale = ShipperInvoices::create($this->shipper, BatchExpiry::today(), null);
        $this->assertSame('82.50', $sale->total);
        CodDeposits::take($this->rider, [$cod->id], ['counted' => 3000], ['cash', null], null);
        $payout = ShipperPayouts::pay($this->shipper, [$cod->id], [], ['cash', null], null);
        $this->assertSame(['195.00', '2805.00'], [$payout->charges, $payout->net_amount]);

        // A payout's bill is not one of these invoices.
        $this->assertSame([$sale->id], ShipperInvoices::made($this->shop->id)->pluck('id')->all());
        $this->get(route('shipper-invoices.statement', $payout->sale_id))->assertNotFound();
    }

    public function test_the_screen_bills_one_shipper_or_every_monthly_one(): void
    {
        $this->terms(['billing' => 'monthly']);
        $second = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Sana', 'phone' => '03003334444']);
        $this->terms(['billing' => 'monthly'], $second);
        $this->delivered();
        $this->delivered(['customer_id' => $second->id]);

        $page = Volt::test('shipper-invoices.index')->assertSee('Nothing to bill up to this date')
            ->set('upTo', BatchExpiry::today())->assertSee('Ali Traders')->assertSee('Sana')->assertSee('Invoice All Monthly Shippers')
            ->set('upTo', now()->addDay()->toDateString())->call('create', $second->id)->assertHasErrors('upTo');
        $this->assertSame(0, Sale::count());

        $page->set('upTo', BatchExpiry::today())->call('createAll')->assertHasNoErrors()->assertSee('Parcel List');
        $this->assertSame(['195.00', '195.00'], Sale::orderBy('id')->pluck('total')->all());
    }

    public function test_the_report_counts_finished_parcels_on_the_day_they_finished(): void
    {
        $today = BatchExpiry::today();
        $this->delivered();
        $this->delivered(['customer_id' => null, 'sender_name' => 'Bilal', 'cod_amount' => '']);
        $this->returned();
        $failed = $this->book();
        RunSheets::dispatch($this->rider, [$failed->id], null);
        ParcelDeliveries::fail($failed->fresh(), 'not_home', null, null);

        $day = new CourierReport('day', $today, $today);
        $this->assertSame(['delivered' => 2, 'failed' => 1, 'rate' => 66.7, 'cod' => 3000.0, 'charges' => 442.5], $day->totals());
        $this->assertCount(1, $day->rows());
        $shippers = collect((new CourierReport('shipper', $today, $today))->rows())->keyBy('label');
        $this->assertSame([1, 1, 50.0], [$shippers['Ali Traders']['delivered'], $shippers['Ali Traders']['failed'], $shippers['Ali Traders']['rate']]);
        $this->assertSame(1, $shippers['Walk-ins']['delivered']);
        $rider = (new CourierReport('rider', $today, $today))->rows()[0];
        $this->assertSame(['Kashif', 2, 1, 3000.0], [$rider['label'], $rider['delivered'], $rider['failed'], $rider['cod']]);
        $this->assertSame([], (new CourierReport('city', now()->subDays(3)->toDateString(), now()->subDays(2)->toDateString()))->rows());

        $this->get(route('reports.courier'))->assertOk()->assertSee('Parcel Report');
        $this->get(route('reports.index'))->assertOk()->assertSee('Shipper invoices');

        foreach (array_keys(CourierReport::BY) as $by) {
            Volt::test('reports.courier')->set('by', $by)->assertOk()->assertSee('3,000.00');
        }
    }
}
