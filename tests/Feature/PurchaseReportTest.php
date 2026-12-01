<?php

namespace Tests\Feature;

use App\Actions\CreateStockIn;
use App\Actions\PurchaseReturns;
use App\Actions\RecordStockInPayment;
use App\Enums\PurchaseGrouping;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\User;
use App\Models\Vendor;
use App\ReportQueries\PurchaseReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The Purchase Report (reports.purchases): the period's purchases, paid and
 * owed for that period only, by vendor, product or receipt, with returns to
 * vendors set against them. A receipt is the lines one Stock In saved
 * together (stock_ins.receipt_id).
 */
class PurchaseReportTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Vendor $haris;

    protected Vendor $zain;

    protected Product $rice;

    protected Product $sugar;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Karim Store', 'business_category' => 'kiryana']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        $this->haris = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Haris Traders']);
        $this->zain = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Zain & Co']);
        $this->rice = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Rice 5kg', 'price' => 1500, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->sugar = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Sugar 1kg', 'price' => 160, 'stock_quantity' => 0, 'details' => ['category' => null]]);
    }

    /** @param array<int, array{0: Product, 1: int, 2: ?float}> $lines */
    protected function receive(array $lines, ?Vendor $vendor, string $status, string $date, ?float $paid = null)
    {
        return CreateStockIn::handle(
            array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1], 'cost_price' => $l[2], 'selling_price' => (float) $l[0]->price], $lines),
            $vendor?->id, $status, $paid, $date, null, $this->owner->id, paymentMethod: $status === 'unpaid' ? null : 'cash',
        );
    }

    public function test_lines_saved_together_share_a_receipt_and_older_lines_stand_alone(): void
    {
        $lines = $this->receive([[$this->rice, 10, 1200], [$this->sugar, 50, 140]], $this->haris, 'paid', '2026-11-03');
        $this->assertSame([$lines[0]->id, $lines[0]->id], $lines->map(fn (StockIn $l) => $l->fresh()->receipt_id)->all());

        $other = $this->receive([[$this->rice, 2, 1200]], $this->zain, 'paid', '2026-11-03')->sole();
        $this->assertSame($other->id, $other->fresh()->receipt_id);

        // A line from before receipts were kept is a receipt of its own.
        $legacy = StockIn::create(['shop_id' => $this->shop->id, 'product_id' => $this->sugar->id, 'product_name' => 'Sugar 1kg', 'quantity' => 5, 'quantity_remaining' => 5, 'cost_price' => 140, 'total_cost' => 700, 'stock_date' => '2026-11-04', 'payment_status' => 'paid', 'amount_paid' => 700]);
        $this->assertNull($legacy->fresh()->receipt_id);
        $this->assertSame($legacy->id, $legacy->fresh()->receiptKey());

        $receipts = (new PurchaseReport('2026-11-01', '2026-11-30'))->grouped(PurchaseGrouping::Receipt);
        $this->assertCount(3, $receipts);
        $first = collect($receipts)->firstWhere('lines', 2);
        $this->assertSame('Haris Traders', $first['sub']);
        $this->assertSame(19000.0, $first['purchases']);
        $this->assertSame($lines[0]->receiptNumber(), $first['label']);
    }

    public function test_paid_and_owed_are_for_the_period_only(): void
    {
        $this->receive([[$this->rice, 10, 1000]], $this->haris, 'unpaid', '2026-10-10');            // last month: owes 10,000
        $this->receive([[$this->rice, 10, 1200]], $this->haris, 'partial', '2026-11-03', 5000);      // owes 7,000
        $this->receive([[$this->sugar, 100, 140]], $this->zain, 'paid', '2026-11-05');               // paid 14,000

        $totals = (new PurchaseReport('2026-11-01', '2026-11-30'))->totals();
        $this->assertSame(26000.0, $totals['purchases']);
        $this->assertSame(19000.0, $totals['paid']);
        $this->assertSame(7000.0, $totals['owed']);
        $this->assertSame(2, $totals['receipts']);

        // A later payment moves money from owed to paid.
        RecordStockInPayment::add(StockIn::where('stock_date', '2026-11-03')->sole(), 2000, $this->owner->id, paymentMethod: 'cash');
        $this->assertSame(5000.0, (new PurchaseReport('2026-11-01', '2026-11-30'))->totals()['owed']);
    }

    public function test_grouped_by_vendor_and_by_product_biggest_first(): void
    {
        $this->receive([[$this->rice, 10, 1200], [$this->sugar, 50, 140]], $this->haris, 'paid', '2026-11-03');
        $this->receive([[$this->sugar, 100, 140]], $this->zain, 'unpaid', '2026-11-05');

        $report = new PurchaseReport('2026-11-01', '2026-11-30');
        $vendors = $report->grouped(PurchaseGrouping::Vendor);
        $this->assertSame(['Haris Traders', 'Zain & Co'], array_column($vendors, 'label'));
        $this->assertSame([19000.0, 14000.0], array_column($vendors, 'purchases'));
        $this->assertSame([0.0, 14000.0], array_column($vendors, 'owed'));

        $products = $report->grouped(PurchaseGrouping::Product);
        $this->assertSame(['Sugar 1kg', 'Rice 5kg'], array_column($products, 'label'));
        $this->assertSame('150', $products[0]['quantity']);

        $this->assertSame(14000.0, (new PurchaseReport('2026-11-01', '2026-11-30', (string) $this->zain->id))->totals()['purchases']);
        $this->assertSame(12000.0, (new PurchaseReport('2026-11-01', '2026-11-30', '', (string) $this->rice->id))->totals()['purchases']);
    }

    public function test_returns_to_vendors_come_off_and_production_is_not_a_purchase(): void
    {
        $batch = $this->receive([[$this->rice, 10, 1200]], $this->haris, 'paid', '2026-11-03')->sole();
        PurchaseReturns::create($this->haris->id, [$batch->id => '2'], 'damaged', null, '2026-11-10', $this->owner->id);

        // Made in-house: moved from ingredients, not bought.
        $run = \App\Models\ProductionRun::create(['shop_id' => $this->shop->id, 'product_id' => $this->sugar->id, 'quantity' => 5, 'made_on' => '2026-11-04', 'total_cost' => 500]);
        StockIn::create(['shop_id' => $this->shop->id, 'product_id' => $this->sugar->id, 'product_name' => 'Sugar 1kg', 'quantity' => 5, 'quantity_remaining' => 5, 'cost_price' => 100, 'total_cost' => 500, 'stock_date' => '2026-11-04', 'payment_status' => 'paid', 'amount_paid' => 500, 'production_run_id' => $run->id]);

        $totals = (new PurchaseReport('2026-11-01', '2026-11-30'))->totals();
        $this->assertSame(12000.0, $totals['purchases']);
        $this->assertSame(2400.0, $totals['returns']);
        $this->assertSame(9600.0, $totals['net']);
    }

    public function test_the_screen_switches_grouping_and_exports(): void
    {
        $this->receive([[$this->rice, 10, 1200]], $this->haris, 'paid', now()->toDateString());

        $this->get(route('reports.purchases'))->assertOk()->assertSee('Purchase Report')->assertSee('Haris Traders');

        Volt::test('reports.purchases')
            ->set('groupBy', 'product')->assertSee('Rice 5kg')
            ->set('groupBy', 'receipt')->assertSee('data-purchase-groups="receipt"', false)
            ->call('exportExcel')->assertFileDownloaded()
            ->call('exportPdf')->assertFileDownloaded();
    }

    public function test_it_needs_stock_in_access_and_vendors_access_for_the_vendor_filter(): void
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['reports', 'sales']]);
        $counter = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);
        $this->actingAs($counter)->get(route('reports.purchases'))->assertForbidden();

        $role->update(['permissions' => ['reports', 'stock-ins']]);
        $this->receive([[$this->rice, 1, 1200]], $this->haris, 'paid', now()->toDateString());
        $this->receive([[$this->sugar, 1, 140]], $this->zain, 'paid', now()->toDateString());

        // No Vendors permission: no vendor list, and a forced vendor id is ignored.
        $this->actingAs($counter->fresh());
        Volt::test('reports.purchases')
            ->assertDontSee('All vendors')
            ->set('vendorId', (string) $this->zain->id)
            ->assertSee('Rs 1,340.00');
    }
}
