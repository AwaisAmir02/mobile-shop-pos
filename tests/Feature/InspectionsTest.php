<?php

namespace Tests\Feature;

use App\Actions\CancelGrn;
use App\Actions\ImportShipments;
use App\Actions\InspectionPlans;
use App\Actions\Inspections;
use App\Actions\LandedCosts;
use App\Actions\PurchaseSuggestions;
use App\Actions\ReceiveGoods;
use App\Actions\SavePurchaseOrder;
use App\Enums\CheckKind;
use App\Enums\InspectionStage;
use App\Enums\InspectionStatus;
use App\Enums\RejectedGoodsStatus;
use App\Enums\RejectReason;
use App\Models\Inspection;
use App\Models\InspectionCheck;
use App\Models\PurchaseOrder;
use App\Models\StockIn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Inspection on arrival: goods for a product with checks wait outside stock,
 * on their receipt, until inspected; what passes goes into stock as the batch
 * it arrived as and is owed, what fails is never in stock nor owed and waits
 * to go back. Products without checks are received exactly as before.
 *
 * Paint has two checks on arrival: Seal intact (pass or fail) and Viscosity
 * (measured, 18-22 s). 20 litre already in stock at Rs 1,500.
 */
class InspectionsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private PurchaseOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('manufacturer', ['purchase_orders_enabled' => true]);
        InspectionPlans::save($this->paint, InspectionStage::Incoming, [
            ['name' => 'Seal intact', 'kind' => CheckKind::PassFail->value],
            ['name' => 'Viscosity', 'kind' => CheckKind::Measure->value, 'min' => '18', 'max' => '22', 'unit' => 's'],
        ]);
        $this->order = SavePurchaseOrder::handle(null, ['vendor_id' => $this->vendor->id, 'branch_id' => null, 'order_date' => '2026-12-01', 'expected_date' => null, 'note' => null], [
            ['product_id' => $this->paint->id, 'quantity' => 50, 'expected_cost' => 1600],
            ['product_id' => $this->steel->id, 'quantity' => 40, 'expected_cost' => 310],
        ], $this->owner->id);
    }

    private function receive(): void
    {
        $lines = $this->order->lines()->orderBy('id')->get();
        ReceiveGoods::handle($this->order->fresh(), [
            ['po_line_id' => $lines[0]->id, 'quantity' => 50, 'cost_price' => 1600, 'selling_price' => 0, 'batch_number' => 'LOT-9'],
            ['po_line_id' => $lines[1]->id, 'quantity' => 40, 'cost_price' => 310, 'selling_price' => 0],
        ], '2026-12-09', null, null, $this->owner->id);
    }

    /** @return array<int|string, string> */
    private function answers(string $seal = 'pass', string $viscosity = '20'): array
    {
        [$sealCheck, $viscosityCheck] = InspectionCheck::orderBy('position')->get()->all();

        return [$sealCheck->id => $seal, $viscosityCheck->id => $viscosity];
    }

    private function owed(): float
    {
        return (float) StockIn::where('vendor_id', $this->vendor->id)->where('status', '!=', 'cancelled')->get()->sum(fn (StockIn $batch) => (float) $batch->total_cost - (float) $batch->amount_paid);
    }

    private function refusal(callable $act): string
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected a refusal.');
    }

    public function test_goods_with_checks_wait_outside_stock_and_the_rest_go_in_as_before(): void
    {
        $this->receive();

        $this->assertEquals(20, $this->paint->fresh()->stock_quantity, 'Paint waits');
        $this->assertEquals(140, $this->steel->fresh()->stock_quantity, 'Steel has no checks');
        $inspection = Inspection::sole();
        $this->assertSame([InspectionStatus::Awaiting, 'QC-0001', 50.0], [$inspection->status, $inspection->reference(), (float) $inspection->quantity]);
        $this->assertNotNull($inspection->grn_line_id);
        $this->assertEquals(12400, $this->owed(), 'Only the steel is owed so far');
        $this->assertSame([$this->paint->id => 50], Inspections::awaiting($this->shop->id, [$this->paint->id]));
    }

    public function test_what_passes_goes_into_stock_and_is_owed_and_what_fails_never_is(): void
    {
        $this->receive();
        $inspection = Inspection::sole();

        $this->assertStringContainsString('Say whether Seal intact passed', $this->refusal(fn () => Inspections::post($inspection, 45, RejectReason::Damaged->value, [], null, $this->owner->id)));
        $this->assertStringContainsString('Say why the rest failed', $this->refusal(fn () => Inspections::post($inspection, 45, '', $this->answers(), null, $this->owner->id)));
        $this->assertStringContainsString('from 0 to 50 litre', $this->refusal(fn () => Inspections::post($inspection, 51, '', $this->answers(), null, $this->owner->id)));

        Inspections::post($inspection, 45, RejectReason::Damaged->value, $this->answers('pass', '23.5'), 'Five tins dented', $this->owner->id);

        $inspection->refresh();
        $this->assertSame([InspectionStatus::Done, 45.0, 5.0, RejectedGoodsStatus::AwaitingReturn], [$inspection->status, (float) $inspection->accepted, (float) $inspection->rejected, $inspection->return_status]);
        $this->assertSame([true, false], array_column($inspection->results, 'passed'), 'Viscosity 23.5 is outside 18-22');
        $this->assertEquals(65, $this->paint->fresh()->stock_quantity);
        $batch = StockIn::find($inspection->stock_in_id);
        $this->assertSame([45.0, 1600.0, 'LOT-9', $inspection->grn_line_id], [(float) $batch->quantity, (float) $batch->cost_price, $batch->batch_number, $batch->grn_line_id]);
        $this->assertEquals(12400 + 45 * 1600, $this->owed());
        $this->assertStringContainsString('already inspected', $this->refusal(fn () => Inspections::post($inspection, 50, '', $this->answers(), null, $this->owner->id)));

        $this->assertStringContainsString('between the day they arrived and today', $this->refusal(fn () => Inspections::sentBack($inspection, '2026-12-01', null)));
        Inspections::sentBack($inspection, '2026-12-10', 'Gate pass 44');
        $this->assertSame(RejectedGoodsStatus::Returned, $inspection->fresh()->return_status);
        $this->assertEquals(12400 + 45 * 1600, $this->owed(), 'Sending back moves no money');
    }

    public function test_a_cancelled_receipt_takes_its_inspections_and_their_batches_with_it(): void
    {
        $this->receive();
        $this->assertStringContainsString('Cancel the receipt instead', $this->refusal(fn () => Inspections::cancel(Inspection::sole())));
        Inspections::post(Inspection::sole(), 50, '', $this->answers(), null, $this->owner->id);

        CancelGrn::handle($this->order->grns()->sole(), $this->owner->id, 'Wrong order');

        $this->assertSame(InspectionStatus::Cancelled, Inspection::sole()->status);
        $this->assertEquals(20, $this->paint->fresh()->stock_quantity);
        $this->assertEquals(0, $this->owed());
    }

    public function test_goods_awaiting_inspection_count_as_coming_and_hold_back_a_landed_charge(): void
    {
        $this->paint->update(['reorder_level' => 30]);
        $this->receive();
        $this->assertNull(PurchaseSuggestions::for($this->shop->fresh(), [$this->paint->id])->first(), '20 in stock and 50 awaiting is over 30');

        $this->openCompany('trading_company', ['purchase_orders_enabled' => true]);
        InspectionPlans::save($this->paint, InspectionStage::Incoming, [['name' => 'Seal intact', 'kind' => CheckKind::PassFail->value]]);
        $order = SavePurchaseOrder::handle(null, ['vendor_id' => $this->vendor->id, 'branch_id' => null, 'order_date' => '2026-12-01', 'expected_date' => null, 'note' => null, 'currency' => 'USD', 'exchange_rate' => '280'],
            [['product_id' => $this->paint->id, 'quantity' => 10, 'expected_cost' => 5]], $this->owner->id);
        $shipment = ImportShipments::create($order, ['lc_number' => 'LC-1'], $this->owner->id);
        ReceiveGoods::handle($order->fresh(), [['po_line_id' => $order->lines()->sole()->id, 'quantity' => 10, 'cost_price' => 5, 'selling_price' => 0]], '2026-12-09', null, null, $this->owner->id, false, $shipment->id);

        $this->assertStringContainsString('awaiting inspection', $this->refusal(fn () => LandedCosts::record($shipment, 'duty', null, 1000, '2026-12-09', 'cash', $this->owner->id)));

        $check = InspectionCheck::where('shop_id', $this->shop->id)->sole();
        Inspections::post(Inspection::where('shop_id', $this->shop->id)->sole(), 10, '', [$check->id => 'pass'], null, $this->owner->id);
        $batch = StockIn::where('product_id', $this->paint->id)->whereNotNull('grn_line_id')->sole();
        $this->assertSame(['USD', 1400.0, 50.0], [$batch->currency?->value ?? $batch->currency, (float) $batch->cost_price, (float) $batch->foreign_total]);
        LandedCosts::record($shipment, 'duty', null, 1000, '2026-12-09', 'cash', $this->owner->id);
        $this->assertEquals(1500, (float) $batch->fresh()->cost_price);
    }

    public function test_stock_in_holds_goods_with_checks_and_refuses_a_part_payment_for_them(): void
    {
        $page = fn () => Livewire::test('stock-ins.create')
            ->set('productId', (string) $this->paint->id)->set('quantity', '10')->set('costPrice', '1500')->set('sellingPrice', '0')->call('addLine')
            ->set('productId', (string) $this->carton->id)->set('quantity', '5')->set('costPrice', '80')->set('sellingPrice', '0')->call('addLine')
            ->set('vendorId', (string) $this->vendor->id);

        $page()->set('paymentStatus', 'partial')->set('amountPaid', '100')->call('save')->assertHasErrors('paymentStatus');
        $this->assertSame(0, Inspection::count());

        $page()->set('paymentStatus', 'paid')->call('save')->assertHasNoErrors();
        $this->assertEquals(20, $this->paint->fresh()->stock_quantity);
        $this->assertEquals(55, $this->carton->fresh()->stock_quantity);
        $inspection = Inspection::sole();
        $this->assertSame([10.0, null, $this->vendor->id], [(float) $inspection->quantity, $inspection->grn_line_id, $inspection->vendor_id]);
        $this->assertEquals(400, (float) StockIn::where('product_id', $this->carton->id)->latest('id')->first()->amount_paid, 'Paid for the cartons only');

        Inspections::cancel($inspection);
        $this->assertSame(InspectionStatus::Cancelled, $inspection->fresh()->status);
    }

    public function test_a_plan_is_checked_and_without_one_nothing_is_inspected(): void
    {
        $this->assertStringContainsString('lowest or highest', $this->refusal(fn () => InspectionPlans::save($this->steel, InspectionStage::Incoming, [['name' => 'Gauge', 'kind' => CheckKind::Measure->value]])));
        $this->assertStringContainsString('at least the lowest', $this->refusal(fn () => InspectionPlans::save($this->steel, InspectionStage::Incoming, [['name' => 'Gauge', 'kind' => CheckKind::Measure->value, 'min' => 5, 'max' => 2]])));

        InspectionPlans::save($this->paint, InspectionStage::Incoming, [['name' => '', 'kind' => CheckKind::PassFail->value]]);
        $this->assertSame([], InspectionPlans::inspected($this->shop, [$this->paint->id], InspectionStage::Incoming), 'All checks blank removes the plan');
        $this->receive();
        $this->assertSame(0, Inspection::count());
        $this->assertEquals(70, $this->paint->fresh()->stock_quantity);
    }
}
