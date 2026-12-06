<?php

namespace Tests\Feature;

use App\Actions\CancelStockIn;
use App\Actions\CreateSale;
use App\Actions\ForeignPayments;
use App\Actions\ImportShipments;
use App\Actions\LandedCosts;
use App\Actions\ReceiveGoods;
use App\Actions\SavePurchaseOrder;
use App\Actions\StartLedger;
use App\Actions\UpdateStockIn;
use App\Actions\VendorInvoices;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\ExchangeDifference;
use App\Models\ImportShipment;
use App\Models\LedgerAccount;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockIn;
use App\ReportQueries\LedgerHealthReport;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An importer (Company group P2): a purchase order in US dollars, received on
 * a shipment at the day's rate, with duty and clearing paid to land it spread
 * into the batches' cost, and the supplier paid in dollars at a later rate,
 * the rupee difference kept as an exchange gain or loss.
 *
 * 100 bearings at $2.50 and 10 pumps at $50 ($750), received at Rs 281:
 * Rs 70,250 and Rs 140,500.
 */
class ImportsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Product $bearing;

    protected Product $pump;

    protected PurchaseOrder $order;

    protected ImportShipment $shipment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('trading_company', ['purchase_orders_enabled' => true]);
        $this->bearing = $this->material('Ball bearing', 'piece', 0, 'Spares');
        $this->pump = $this->material('Hydraulic pump', 'piece', 0, 'Machinery');

        $this->order = SavePurchaseOrder::handle(null, [
            'vendor_id' => $this->vendor->id, 'branch_id' => null, 'order_date' => '2026-12-01', 'expected_date' => null, 'note' => null,
            'currency' => 'USD', 'exchange_rate' => '280',
        ], [
            ['product_id' => $this->bearing->id, 'quantity' => 100, 'expected_cost' => 2.5],
            ['product_id' => $this->pump->id, 'quantity' => 10, 'expected_cost' => 50],
        ], $this->owner->id);

        $this->shipment = ImportShipments::create($this->order, ['lc_number' => 'LC-778', 'lc_bank' => 'HBL', 'lc_date' => '2026-12-01', 'bl_number' => 'MAEU-1', 'shipped_on' => '2026-12-02'], $this->owner->id);
    }

    protected function received(): void
    {
        $lines = $this->order->lines()->get();
        ReceiveGoods::handle($this->order->fresh(), [
            ['po_line_id' => $lines[0]->id, 'quantity' => 100, 'cost_price' => 2.5, 'selling_price' => 1200],
            ['po_line_id' => $lines[1]->id, 'quantity' => 10, 'cost_price' => 50, 'selling_price' => 25000],
        ], '2026-12-08', null, null, $this->owner->id, false, $this->shipment->id, '281');
    }

    protected function batch(Product $product): StockIn
    {
        return StockIn::where('product_id', $product->id)->sole();
    }

    public function test_a_shipment_is_tracked_and_received_against_in_dollars_at_the_days_rate(): void
    {
        $this->assertSame(['SHP-0001', 'In transit'], [$this->shipment->reference(), $this->shipment->stage()]);

        $this->received();
        $bearings = $this->batch($this->bearing);

        $this->assertSame([702.5, 70250.0, 'USD', 281.0, 250.0], [(float) $bearings->cost_price, (float) $bearings->total_cost, $bearings->currency->value, (float) $bearings->exchange_rate, (float) $bearings->foreign_total]);
        $this->assertSame(140500.0, (float) $this->batch($this->pump)->total_cost);
        $this->assertSame(750.0, ForeignPayments::owedOnOrder($this->order));
        $this->assertSame($this->shipment->id, DB::table('grns')->value('import_shipment_id'));

        ImportShipments::update($this->shipment, ['lc_number' => 'LC-778', 'shipped_on' => '2026-12-02', 'arrived_on' => '2026-12-07', 'cleared_on' => '2026-12-08']);
        $this->assertSame('Cleared', $this->shipment->fresh()->stage());

        // Received goods keep it; dates are checked.
        $this->assertRefused(fn () => ImportShipments::cancel($this->shipment->fresh()));
        $this->assertRefused(fn () => ImportShipments::update($this->shipment->fresh(), ['shipped_on' => '2026-12-05', 'arrived_on' => '2026-12-04']));
    }

    public function test_only_an_importer_orders_in_a_foreign_currency_and_a_rate_is_required(): void
    {
        $this->assertRefused(fn () => SavePurchaseOrder::handle(null, ['vendor_id' => $this->vendor->id, 'branch_id' => null, 'order_date' => '2026-12-01', 'expected_date' => null, 'note' => null, 'currency' => 'USD', 'exchange_rate' => ''],
            [['product_id' => $this->bearing->id, 'quantity' => 1, 'expected_cost' => 1]], $this->owner->id));

        $this->openCompany('manufacturer', ['purchase_orders_enabled' => true]);
        $this->assertRefused(fn () => SavePurchaseOrder::handle(null, ['vendor_id' => $this->vendor->id, 'branch_id' => null, 'order_date' => '2026-12-01', 'expected_date' => null, 'note' => null, 'currency' => 'USD', 'exchange_rate' => '280'],
            [['product_id' => $this->steel->id, 'quantity' => 1, 'expected_cost' => 1]], $this->owner->id));
    }

    public function test_duty_is_spread_by_value_into_the_batches_cost_and_leaves_cash(): void
    {
        $this->received();
        $this->assertRefused(fn () => LandedCosts::record($this->shipment, 'duty', null, 0, '2026-12-08', 'cash', $this->owner->id));

        LandedCosts::record($this->shipment, 'duty', 'Customs GD 1123', 21075, '2026-12-08', 'cash', $this->owner->id);

        $bearings = $this->batch($this->bearing);
        $this->assertSame([772.75, 7025.0, 70250.0], [(float) $bearings->cost_price, (float) $bearings->landed_cost, (float) $bearings->total_cost], 'The vendor is still owed the same.');
        $this->assertSame([15455.0, 14050.0], [(float) $this->batch($this->pump)->cost_price, (float) $this->batch($this->pump)->landed_cost]);

        $summary = LandedCosts::summary($this->shipment);
        $this->assertSame([21075.0, 210750.0, 702.5], [$summary['charges'], $summary['goods'], $summary['byBatch'][0]['unitBefore']]);

        $cash = (new MoneyFlow($this->shop->id))->movements('2026-12-08', '2026-12-08')->where('source', 'landed');
        $this->assertSame(-21075.0, round((float) $cash->sum('amount'), 2));
    }

    public function test_by_quantity_and_a_charge_after_some_were_sold_sends_their_share_to_adjustments(): void
    {
        $this->received();
        ImportShipments::update($this->shipment, ['shipped_on' => '2026-12-02', 'allocation_basis' => 'quantity']);
        LandedCosts::record($this->shipment, 'clearing', null, 1100, '2026-12-09', 'cash', $this->owner->id);
        $this->assertSame([712.5, 14060.0], [(float) $this->batch($this->bearing)->cost_price, (float) $this->batch($this->pump)->cost_price]);

        // The basis is fixed once a charge is spread by it.
        $this->assertRefused(fn () => ImportShipments::update($this->shipment->fresh(), ['allocation_basis' => 'value']));

        CreateSale::handle(lines: [['product_id' => $this->bearing->id, 'quantity' => 40, 'discount' => 0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 48000, paymentMethod: 'cash');
        $charge = LandedCosts::record($this->shipment, 'freight', 'Inland', 1100, '2026-12-10', 'cash', $this->owner->id);
        $bearingShare = $charge->allocations->firstWhere('stock_in_id', $this->batch($this->bearing)->id);

        $this->assertSame([1000.0, 600.0, 400.0], [(float) $bearingShare->amount, (float) $bearingShare->inventory_amount, (float) $bearingShare->sold_amount]);
    }

    public function test_a_charge_is_taken_back_out_only_while_its_batches_are_untouched(): void
    {
        $this->received();
        $first = LandedCosts::record($this->shipment, 'duty', null, 21075, '2026-12-08', 'cash', $this->owner->id);
        $second = LandedCosts::record($this->shipment, 'port', null, 2107.5, '2026-12-08', 'cash', $this->owner->id);

        // The later one first.
        $this->assertRefused(fn () => LandedCosts::cancel($first, 'wrong', $this->owner->id));
        LandedCosts::cancel($second, 'wrong', $this->owner->id);
        $this->assertSame(772.75, (float) $this->batch($this->bearing)->cost_price);

        CreateSale::handle(lines: [['product_id' => $this->bearing->id, 'quantity' => 1, 'discount' => 0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 1200, paymentMethod: 'cash');
        $this->assertRefused(fn () => LandedCosts::cancel($first->fresh(), 'wrong', $this->owner->id));
        $this->assertSame(0.0, round((float) (new MoneyFlow($this->shop->id))->movements('2026-12-08', '2026-12-08')->where('source', 'landed')->sum('amount') + 21075, 2), 'A cancelled charge leaves Cash & Balances.');
    }

    public function test_an_imported_batch_refuses_a_vendor_invoice_a_cost_edit_and_a_cancel_while_charges_are_in_it(): void
    {
        $this->received();
        LandedCosts::record($this->shipment, 'duty', null, 21075, '2026-12-08', 'cash', $this->owner->id);
        $bearings = $this->batch($this->bearing);

        $this->assertRefused(fn () => VendorInvoices::record(['vendor_id' => $this->vendor->id, 'invoice_number' => 'INV-1', 'invoice_date' => '2026-12-08', 'note' => null], [['grn_line_id' => $bearings->grn_line_id, 'billed_quantity' => 100, 'billed_unit_cost' => 700]], [], $this->owner->id), 'imported');
        $this->assertRefused(fn () => UpdateStockIn::handle($bearings, ['quantity' => 100, 'cost_price' => 700, 'selling_price' => 1200, 'vendor_id' => $this->vendor->id], $this->owner->id), 'imported');
        $this->assertRefused(fn () => CancelStockIn::handle($bearings, $this->owner->id, 'x'), 'Import charges');
    }

    public function test_paying_the_supplier_in_dollars_settles_at_the_booked_rate_and_keeps_the_difference(): void
    {
        $this->received();

        // $100 at 279: the oldest batch, booked at 281, Rs 200 fewer rupees out.
        [$first] = ForeignPayments::payVendor($this->order, 100, 279, 'cash', $this->owner->id);
        $this->assertSame([28100.0, -200.0, 200.0], [(float) $this->batch($this->bearing)->amount_paid, (float) $first->amount, $first->gain()]);

        // The rest, $650 at 285: Rs 182,650 booked, Rs 185,250 out.
        $this->assertRefused(fn () => ForeignPayments::payVendor($this->order, 650.01, 285, 'cash', $this->owner->id), 'Only USD 650.00');
        ForeignPayments::payVendor($this->order, 650, 285, 'cash', $this->owner->id);

        $this->assertSame(0.0, ForeignPayments::owedOnOrder($this->order));
        $this->assertSame([0.0, 0.0], [$this->batch($this->bearing)->amountOwed(), $this->batch($this->pump)->amountOwed()]);
        $this->assertSame(-2400.0, round(ExchangeDifference::all()->sum(fn ($d) => $d->gain()), 2));

        $flow = (new MoneyFlow($this->shop->id))->movements('2026-12-10', '2026-12-10');
        $this->assertSame(-(27900.0 + 185250.0), round((float) $flow->whereIn('source', ['vendor', 'fx'])->sum('amount'), 2), 'What really left cash.');
    }

    public function test_the_ledger_carries_landed_cost_and_the_exchange_loss_and_stays_healthy(): void
    {
        // From the start, so the loss posts rather than being history before the ledger.
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }

        $this->received();
        LandedCosts::record($this->shipment, 'duty', null, 21075, '2026-12-08', 'cash', $this->owner->id);
        CreateSale::handle(lines: [['product_id' => $this->bearing->id, 'quantity' => 40, 'discount' => 0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 48000, paymentMethod: 'cash');
        LandedCosts::record($this->shipment, 'clearing', null, 2107.5, '2026-12-10', 'cash', $this->owner->id);
        ForeignPayments::payVendor($this->order, 750, 285, 'cash', $this->owner->id);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);

        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));

        $fx = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::EXCHANGE_DIFFERENCE)->value('id');
        $this->assertSame(3000.0, round(DB::table('ledger_lines')->where('ledger_account_id', $fx)->sum('amount_paise') / 100, 2), '$750 booked at 281, paid at 285: a Rs 3,000 loss.');
    }

    public function test_the_screens_order_in_dollars_receive_on_the_shipment_charge_it_and_pay(): void
    {
        Volt::test('purchase-orders.form')
            ->set('vendorId', (string) $this->vendor->id)->set('currency', 'EUR')->set('exchangeRate', '300')
            ->set('lines.1.product_id', (string) $this->pump->id)->set('lines.1.quantity', '2')->set('lines.1.expected_cost', '40')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(['EUR', 300.0], [PurchaseOrder::latest('id')->first()->currency->value, (float) PurchaseOrder::latest('id')->first()->exchange_rate]);

        $this->get(route('purchase-orders.show', $this->order))->assertSee('data-order-shipments', false)->assertSee('SHP-0001')->assertSee('USD 750.00');

        $receive = Volt::test('purchase-orders.receive', ['order' => $this->order->id])->assertSet('importShipmentId', (string) $this->shipment->id)->assertSet('exchangeRate', '280');
        $receive->set('exchangeRate', '281')->call('save')->assertHasNoErrors();
        $this->assertSame(140500.0, (float) $this->batch($this->pump)->total_cost);

        Volt::test('import-shipments.show', ['shipment' => $this->shipment])
            ->set('tracking.bl_number', 'MAEU-9')->set('tracking.arrived_on', '2026-12-07')->call('saveTracking')->assertHasNoErrors()
            ->set('chargeKind', 'duty')->set('chargeAmount', '21075')->call('addCharge')->assertHasNoErrors()
            ->assertSee('Rs 772.75');
        $this->assertSame(['MAEU-9', 'Arrived'], [$this->shipment->fresh()->bl_number, $this->shipment->fresh()->stage()]);

        $charge = \App\Models\LandedCharge::sole();
        Volt::test('import-shipments.show', ['shipment' => $this->shipment])->call('cancelCharge', $charge->id)->assertHasNoErrors();
        $this->assertTrue($charge->fresh()->isCancelled());

        Volt::test('purchase-orders.show', ['order' => $this->order->id])
            ->assertSee('data-pay-in-currency', false)
            ->set('foreignAmount', '750')->set('paymentRate', '285')->call('payInCurrency')->assertHasNoErrors();
        $this->assertSame(0.0, ForeignPayments::owedOnOrder($this->order));

        $this->get(route('import-shipments.index', ['show' => 'open']))->assertOk()->assertSee('SHP-0001');
    }

    public function test_the_shipment_screens_are_for_importers_only(): void
    {
        $this->get(route('import-shipments.index'))->assertOk();

        $this->openCompany('manufacturer', ['purchase_orders_enabled' => true]);
        $this->get(route('import-shipments.index'))->assertNotFound();
        $this->get(route('purchase-orders.create'))->assertOk()->assertDontSee('data-order-currency', false);
    }

    protected function assertRefused(callable $call, ?string $message = null): void
    {
        try {
            $call();
            $this->fail('Should have been refused.');
        } catch (ValidationException $e) {
            $this->addToAssertionCount(1);

            if ($message !== null) {
                $this->assertStringContainsString($message, collect($e->errors())->flatten()->implode(' '));
            }
        }
    }
}
