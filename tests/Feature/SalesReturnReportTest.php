<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\SaleReturns;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\User;
use App\ReportQueries\SalesReturnReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The Sales Return report (reports.sales-returns): every return in a period
 * with how it was settled and what happened to the goods, cancelled ones
 * only on request and never in a total.
 */
class SalesReturnReportTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Customer $ayesha;

    protected Product $kurta;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Libas', 'business_category' => 'clothing']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->ayesha = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001234567']);
        $this->actingAs($this->owner);
        $this->kurta = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Lawn Kurta', 'price' => 2000, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        CreateStockIn::handle([['product_id' => $this->kurta->id, 'quantity' => 20, 'cost_price' => 1200, 'selling_price' => 2000]], null, 'paid', null, '2026-11-01', null, $this->owner->id);
    }

    protected function sell(int $quantity, float $paid, ?Customer $customer = null): Sale
    {
        return CreateSale::handle(
            lines: [['product_id' => $this->kurta->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]],
            invoiceDiscount: 0, customerId: $customer?->id, userId: $this->owner->id,
            saleDate: '2026-11-10', amountPaid: $paid, paymentMethod: $paid > 0 ? 'cash' : null,
        );
    }

    protected function giveBack(Sale $sale, int $quantity, string $date, string $disposition = 'restock', string $refundTo = SaleReturns::REFUND_AUTO, ?string $reason = null): SaleReturn
    {
        return SaleReturns::create($sale->fresh(), ['p'.$this->kurta->id => ['quantity' => (string) $quantity, 'disposition' => $disposition]], 'cash', null, $reason, $this->owner->id, $date, byOwner: true, refundTo: $refundTo);
    }

    public function test_each_return_is_listed_with_its_refund_split_and_stock_outcome(): void
    {
        $paid = $this->sell(2, 4000, $this->ayesha);
        $unpaid = $this->sell(1, 0, $this->ayesha);

        $cash = $this->giveBack($paid, 1, '2026-11-12', reason: 'Wrong size');
        $credit = $this->giveBack($paid, 1, '2026-11-13', 'damaged', SaleReturns::REFUND_CREDIT);
        $offDues = $this->giveBack($unpaid, 1, '2026-11-14');

        $report = new SalesReturnReport('2026-11-01', '2026-11-30');
        $this->assertSame([$offDues->id, $credit->id, $cash->id], $report->returns()->pluck('id')->all());

        $this->assertSame([
            'count' => 3, 'value' => 6000.0, 'cash' => 2000.0, 'credit' => 2000.0, 'exchange' => 0.0,
            'dueReduction' => 2000.0, 'restocked' => 4000.0, 'writtenOff' => 2000.0,
        ], $report->totals());

        $rows = collect($report->tableRows(forExcel: false))->keyBy(0);
        $this->assertSame('Rs 2,000.00', $rows[$cash->number()][6]);
        $this->assertSame('Cash', $rows[$cash->number()][7]);
        $this->assertSame('Wrong size', $rows[$cash->number()][12]);
        $this->assertSame('Written off', $rows[$credit->number()][11]);
        $this->assertSame('Rs 2,000.00', $rows[$credit->number()][8]);
        $this->assertSame('Rs 2,000.00', $rows[$offDues->number()][10]);
        $this->assertSame('Back in stock', $rows[$offDues->number()][11]);
    }

    public function test_dates_customer_and_cancelled_filters(): void
    {
        $toAyesha = $this->sell(2, 4000, $this->ayesha);
        $walkIn = $this->sell(1, 2000);
        $this->giveBack($toAyesha, 1, '2026-11-12');
        $late = $this->giveBack($walkIn, 1, '2026-11-18');
        $gone = $this->giveBack($toAyesha, 1, '2026-11-15');
        SaleReturns::cancel($gone, $this->owner->id);

        $this->assertSame(1, (new SalesReturnReport('2026-11-16', '2026-11-30'))->totals()['count']);
        $this->assertSame(1, (new SalesReturnReport('2026-11-01', '2026-11-30', (string) $this->ayesha->id))->totals()['count']);
        $this->assertSame(2, (new SalesReturnReport('2026-11-01', '2026-11-30'))->totals()['count']);

        $cancelled = new SalesReturnReport('2026-11-01', '2026-11-30', cancelledOnly: true);
        $this->assertSame([$gone->id], $cancelled->returns()->pluck('id')->all());
        $this->assertSame(0, $cancelled->totals()['count']);
        $this->assertSame('Cancelled', $cancelled->tableRows(false)[0][14]);
        $this->assertNotNull($late);
    }

    public function test_the_total_matches_the_returns_on_the_sales_report(): void
    {
        $sale = $this->sell(3, 6000, $this->ayesha);
        $this->giveBack($sale, 1, '2026-11-12');
        $this->giveBack($sale, 1, '2026-11-13', 'damaged');

        $this->assertSame(
            (new \App\ReportQueries\SalesReport('2026-11-01', '2026-11-30'))->totalReturns(),
            (new SalesReturnReport('2026-11-01', '2026-11-30'))->totals()['value'],
        );
    }

    public function test_the_screen_lists_and_exports_and_needs_returns_access(): void
    {
        $sale = $this->sell(1, 2000, $this->ayesha);
        $return = $this->giveBack($sale, 1, now()->toDateString(), reason: 'Faded');

        $this->get(route('reports.sales-returns'))->assertOk()->assertSee($return->number())->assertSee('Faded')->assertSee('Back in stock');
        Volt::test('reports.sales-returns')->call('exportExcel')->assertFileDownloaded()->call('exportPdf')->assertFileDownloaded();

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['reports', 'sales']]);
        $counter = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);
        $this->actingAs($counter)->get(route('reports.sales-returns'))->assertForbidden();
    }
}
