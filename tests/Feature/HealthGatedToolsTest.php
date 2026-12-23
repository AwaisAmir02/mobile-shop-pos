<?php

namespace Tests\Feature;

use App\Actions\CreateStockIn;
use App\Actions\Dispensing;
use App\Actions\HealthClaims;
use App\Actions\HealthSetup;
use App\Actions\LabOrders;
use App\Actions\PatientPrescriptions;
use App\Actions\Visits;
use App\Enums\ClaimDocument;
use App\Enums\ClaimStatus;
use App\Enums\LabFlag;
use App\Enums\LabOrderStatus;
use App\Enums\PayerKind;
use App\Models\ClinicalAmendment;
use App\Models\HealthPayer;
use App\Models\Product;
use App\Models\StockIn;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;
use Throwable;

/** The plan-gated tools: lab results with ranges and amendments, the dispensary from stock, and panel claims. */
class HealthGatedToolsTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic();
    }

    public function test_lab_results_are_flagged_signed_and_only_amended_after(): void
    {
        $test = HealthSetup::saveTest($this->shop->id, ['name' => 'Haemoglobin', 'price' => 600], [['name' => 'Hb', 'unit' => 'g/dL', 'range_low' => 12, 'range_high' => 16]]);
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);
        $order = LabOrders::order($this->asad, $test, $visit, null, null, $this->owner);
        $result = $order->results()->first();

        LabOrders::enter($order, [$result->id => '17.2'], 'Repeat in a week', $this->owner);
        $this->assertSame(LabFlag::High, $result->fresh()->flag);
        LabOrders::sign($order->fresh(), $this->owner);
        $this->assertSame(LabOrderStatus::Done, $order->fresh()->status);

        $this->expectsRefusal(fn () => $result->fresh()->update(['value' => '13']));
        LabOrders::amendResult($order->fresh(), $result->fresh(), '13.4', 'Sample re-run', $this->owner);
        $this->assertSame('13.4', $result->fresh()->value);
        $this->assertSame(LabFlag::Normal, $result->fresh()->flag);
        $amendment = ClinicalAmendment::latest('id')->first();
        $this->assertSame(['17.2', '13.4', 'Sample re-run'], [$amendment->before, $amendment->after, $amendment->reason]);

        // Ordered at a visit, it goes on the visit's bill.
        $sale = Visits::bill($visit->fresh(), [], 0, 0, null, null, $this->owner);
        $this->assertSame(2100.0, (float) $sale->total);
        $this->assertSame($sale->id, $order->fresh()->sale_id);
    }

    public function test_the_dispensary_gives_out_a_signed_prescription_earliest_expiry_first(): void
    {
        HealthSetup::startDispensary($this->shop);
        $panadol = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Panadol 500mg', 'unit' => 'piece', 'price' => 5,
            'cost_price' => 3, 'stock_quantity' => 0, 'details' => ['category' => 'Medicines']]);
        $vendor = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Pharma Dist']);
        CreateStockIn::handle([
            ['product_id' => $panadol->id, 'quantity' => 50, 'cost_price' => 3, 'selling_price' => 5, 'expiry_date' => '2027-12-31'],
            ['product_id' => $panadol->id, 'quantity' => 50, 'cost_price' => 3, 'selling_price' => 5, 'expiry_date' => '2027-03-31'],
        ], $vendor->id, 'paid', null, '2026-11-01', null, $this->owner->id);

        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);
        $rx = PatientPrescriptions::create($visit, $this->owner);
        PatientPrescriptions::save($rx, [['product_id' => $panadol->id, 'medicine' => 'Panadol 500mg', 'dose' => '2 tablets', 'frequency' => 'tds', 'days' => 3]], null, $this->owner);
        $item = $rx->items()->first();
        $this->assertSame('18', (string) (float) $item->quantity, '2 a dose, 3 times a day, 3 days');

        $this->expectsRefusal(fn () => Dispensing::dispense($rx->fresh(), [], 0, null, null, $this->owner), ValidationException::class);
        PatientPrescriptions::sign($rx->fresh(), $this->owner);
        $sale = Dispensing::dispense($rx->fresh(), [$item->id => 18], 90, 'cash', null, $this->owner);

        $this->assertSame(90.0, (float) $sale->total);
        $this->assertSame(32.0, (float) StockIn::where('expiry_date', '2027-03-31')->value('quantity_remaining'));
        $this->assertSame(50.0, (float) StockIn::where('expiry_date', '2027-12-31')->value('quantity_remaining'));
        $this->expectsRefusal(fn () => Dispensing::dispense($rx->fresh(), [], 0, null, null, $this->owner), ValidationException::class);
    }

    public function test_a_claim_moves_only_forward_and_keeps_its_papers(): void
    {
        $sehat = HealthPayer::where('shop_id', $this->shop->id)->where('kind', PayerKind::SehatCard->value)->firstOrFail();
        $claim = HealthClaims::open($this->asad, $sehat, null, null, 25000, 'SC-778', [ClaimDocument::ItemizedBill->value], $this->owner->id);
        $this->assertSame(ClaimStatus::Draft, $claim->status);

        $this->expectsRefusal(fn () => HealthClaims::move($claim, ClaimStatus::Paid), ValidationException::class);
        HealthClaims::move($claim, ClaimStatus::Submitted);
        HealthClaims::move($claim->fresh(), ClaimStatus::Approved, 22000);
        $paid = HealthClaims::move($claim->fresh(), ClaimStatus::Paid);

        $this->assertSame(22000.0, (float) $paid->amount_paid);
        $this->assertSame([ClaimDocument::ItemizedBill->value], array_map(fn ($d) => $d instanceof ClaimDocument ? $d->value : $d, (array) $paid->documents));
    }

    /** @param  class-string<Throwable>  $type */
    protected function expectsRefusal(callable $attempt, string $type = LogicException::class): void
    {
        try {
            $attempt();
            $this->fail('It should have been refused.');
        } catch (Throwable $e) {
            $this->assertInstanceOf($type, $e);
        }
    }
}
