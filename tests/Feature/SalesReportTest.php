<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\SaleReturns;
use App\Enums\ReportPeriod;
use App\Models\Customer;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\ReportQueries\SalesReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The Sales Report (reports.sales): customer, cashier, payment method,
 * category and product filters, outstanding scoped to what is shown, day and
 * month subtotals, and the export. Sales History keeps its running balance
 * when nothing is filtered.
 */
class SalesReportTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected User $cashier;

    protected Customer $ayesha;

    protected Product $phone;

    protected Product $cover;

    protected function setUp(): void
    {
        parent::setUp();

        // Midday UTC: the shop's day (Karachi) and the server's day agree.
        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Phone Point', 'business_category' => 'mobile_electronics']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'name' => 'Owner']);
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['sales', 'reports']]);
        $this->cashier = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'name' => 'Bilal']);
        $this->ayesha = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001234567']);
        $this->actingAs($this->owner);

        MainCategory::ensureDefaultsExist($this->shop->id);
        $this->phone = Product::create(['shop_id' => $this->shop->id, 'type' => 'mobile', 'name' => 'Phone', 'price' => 10000, 'stock_quantity' => 0, 'details' => []]);
        $this->cover = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Cover', 'price' => 500, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        CreateStockIn::handle([
            ['product_id' => $this->phone->id, 'quantity' => 10, 'cost_price' => 8000, 'selling_price' => 10000],
            ['product_id' => $this->cover->id, 'quantity' => 20, 'cost_price' => 200, 'selling_price' => 500],
        ], null, 'paid', null, '2026-10-01', null, $this->owner->id);
    }

    /** @param array<int, array{0: Product, 1: int}> $lines */
    protected function sell(array $lines, float $paid, string $date, ?Customer $customer = null, ?User $by = null, ?string $method = 'cash', float $discount = 0): Sale
    {
        return CreateSale::handle(
            lines: array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1], 'discount' => 0.0, 'custom_price' => null], $lines),
            invoiceDiscount: $discount,
            customerId: $customer?->id,
            userId: ($by ?? $this->owner)->id,
            saleDate: $date,
            amountPaid: $paid,
            paymentMethod: $paid > 0 ? $method : null,
            shopAccountId: $paid > 0 && $method === 'account' ? \App\Models\ShopAccount::firstOrCreate(['shop_id' => $this->shop->id, 'name' => 'Meezan'], ['provider_type' => 'Bank'])->id : null,
        );
    }

    protected function report(array $filters = []): SalesReport
    {
        return new SalesReport(
            $filters['from'] ?? '2026-11-01', $filters['to'] ?? '2026-11-30', false,
            (string) ($filters['customer'] ?? ''), (string) ($filters['cashier'] ?? ''), (string) ($filters['method'] ?? ''),
            (string) ($filters['category'] ?? ''), (string) ($filters['product'] ?? ''),
        );
    }

    public function test_outstanding_is_for_the_sales_shown_not_all_time(): void
    {
        $this->sell([[$this->phone, 1]], 4000, '2026-10-15', $this->ayesha);   // owes 6,000 from October
        $this->sell([[$this->cover, 2]], 0, '2026-11-05', $this->ayesha);      // owes 1,000 this month
        $this->sell([[$this->cover, 1]], 500, '2026-11-06');

        $this->assertSame(1000.0, $this->report()->outstandingInRange());
        $this->assertSame(7000.0, $this->report()->totalOutstanding()); // the running balance is still there

        $cards = collect($this->report()->summaryCards())->pluck('value', 'label');
        $this->assertSame('Rs 1,000.00', $cards['Total Outstanding']);

        // Nothing filtered: the same all-time figure and wording as before.
        $all = collect((new SalesReport)->summaryCards())->keyBy('label')['Total Outstanding'];
        $this->assertSame('Rs 7,000.00', $all['value']);
        $this->assertSame('Across all customers who currently owe money', $all['sub']);
    }

    public function test_customer_cashier_and_payment_method_filters(): void
    {
        $this->sell([[$this->cover, 1]], 500, '2026-11-05', $this->ayesha);
        $this->sell([[$this->cover, 2]], 1000, '2026-11-05', null, $this->cashier);
        $this->sell([[$this->phone, 1]], 10000, '2026-11-06', null, null, 'account');

        $this->assertSame(500.0, $this->report(['customer' => $this->ayesha->id])->totalRevenue());
        $this->assertSame(1000.0, $this->report(['cashier' => $this->cashier->id])->totalRevenue());
        $this->assertSame(10000.0, $this->report(['method' => 'account'])->totalRevenue());
        $this->assertSame(1500.0, $this->report(['method' => 'cash'])->totalRevenue());
    }

    public function test_category_and_product_pick_invoices_and_say_what_their_lines_sold(): void
    {
        $this->sell([[$this->phone, 1], [$this->cover, 2]], 11000, '2026-11-05');
        $this->sell([[$this->cover, 1]], 500, '2026-11-06');

        $byProduct = $this->report(['product' => $this->phone->id]);
        $this->assertSame(11000.0, $byProduct->totalRevenue()); // the whole invoice
        $this->assertSame(['quantity' => 1.0, 'sales' => 10000.0], $byProduct->itemTotals());

        $byCategory = $this->report(['category' => 'accessory']);
        $this->assertSame(11500.0, $byCategory->totalRevenue());
        $this->assertSame(['quantity' => 3.0, 'sales' => 1500.0], $byCategory->itemTotals());

        $this->assertNull($this->report()->itemTotals());
    }

    public function test_returns_and_net_follow_the_filters_and_are_dated_when_goods_came_back(): void
    {
        $toAyesha = $this->sell([[$this->cover, 2]], 1000, '2026-11-05', $this->ayesha);
        $this->sell([[$this->cover, 2]], 1000, '2026-11-05');
        SaleReturns::create($toAyesha->fresh(), ['p'.$this->cover->id => ['quantity' => '1', 'disposition' => 'restock']], 'cash', null, null, $this->owner->id, '2026-11-07');

        $this->assertSame(500.0, $this->report()->totalReturns());
        $this->assertSame(500.0, $this->report(['customer' => $this->ayesha->id])->totalReturns());
        $this->assertSame(0.0, $this->report(['cashier' => $this->cashier->id])->totalReturns());

        $days = collect($this->report()->subtotals(ReportPeriod::Day))->keyBy('period');
        $this->assertSame(2000.0, $days['2026-11-05']['revenue']);
        $this->assertSame(500.0, $days['2026-11-07']['returns']);
        $this->assertSame(-500.0, $days['2026-11-07']['net']);
    }

    public function test_day_and_month_subtotals_add_up_to_the_totals(): void
    {
        $this->sell([[$this->cover, 1]], 500, '2026-10-30');
        $this->sell([[$this->cover, 2]], 0, '2026-11-02', $this->ayesha, null, 'cash', 100);
        $this->sell([[$this->phone, 1]], 10000, '2026-11-02');

        $report = $this->report(['from' => '2026-10-01']);
        $months = $report->subtotals(ReportPeriod::Month);
        $this->assertSame(['2026-11', '2026-10'], array_column($months, 'period'));
        $this->assertSame('Nov 2026', $months[0]['label']);
        $this->assertSame(10900.0, $months[0]['revenue']);
        $this->assertSame(100.0, $months[0]['discount']);
        $this->assertSame(900.0, $months[0]['outstanding']);
        $this->assertSame($report->totalRevenue(), array_sum(array_column($months, 'revenue')));
        $this->assertSame($report->outstandingInRange(), array_sum(array_column($months, 'outstanding')));
        $this->assertCount(2, $report->subtotals(ReportPeriod::Day));
    }

    public function test_the_screen_filters_shows_subtotals_and_exports_both_tables(): void
    {
        $this->sell([[$this->cover, 2]], 1000, now()->toDateString(), $this->ayesha);

        $this->get(route('reports.sales'))->assertOk()->assertSee('Sales Report')->assertSee('data-sales-subtotals', false);

        Volt::test('reports.sales')
            ->set('customerId', (string) $this->ayesha->id)
            ->assertSee('Rs 1,000.00')
            ->set('period', 'month')
            ->assertSee('Nov 2026')
            ->call('exportExcel')->assertFileDownloaded()
            ->call('exportPdf')->assertFileDownloaded();
    }

    public function test_it_needs_reports_and_sales_access(): void
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Stock only', 'permissions' => ['reports', 'stock-ins']]);
        $stock = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);

        $this->actingAs($stock)->get(route('reports.sales'))->assertForbidden();
        $this->actingAs($this->cashier)->get(route('reports.sales'))->assertOk();
    }
}
