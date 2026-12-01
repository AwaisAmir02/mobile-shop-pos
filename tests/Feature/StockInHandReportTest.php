<?php

namespace Tests\Feature;

use App\Actions\CreateStockIn;
use App\Enums\StockLevel;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\ReportQueries\ProductReport;
use App\ReportQueries\StockReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Stock in Hand (reports.stock): each product's stock today, valued batch by
 * batch exactly as the Products report's totals, subtotalled by category, and
 * narrowed to low or out of stock.
 */
class StockInHandReportTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Shop::create(['name' => 'Phone Point', 'business_category' => 'mobile_electronics']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        MainCategory::ensureDefaultsExist($this->shop->id);
    }

    protected function product(string $name, string $type, float $price, ?float $cost = null, int $stock = 0): Product
    {
        return Product::create(['shop_id' => $this->shop->id, 'type' => $type, 'name' => $name, 'price' => $price, 'cost_price' => $cost, 'stock_quantity' => $stock, 'details' => $type === 'accessory' ? ['category' => null] : []]);
    }

    protected function batch(Product $product, int $quantity, float $cost, float $selling): void
    {
        CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => $selling]], null, 'paid', null, '2026-11-01', null, $this->owner->id);
    }

    public function test_each_row_is_valued_batch_by_batch_and_the_totals_match_the_products_report(): void
    {
        $phone = $this->product('Phone', 'mobile', 10000);
        $this->batch($phone, 2, 8000, 10000);
        $this->batch($phone, 1, 8500, 10500);
        // Three typed on the product with no batch: valued at the product's own cost and price.
        $cover = $this->product('Cover', 'accessory', 500, 200, 3);

        $report = new StockReport;
        $rows = collect($report->rows())->keyBy('name');
        $this->assertSame(24500.0, $rows['Phone']['cost']);
        $this->assertSame(30500.0, $rows['Phone']['selling']);
        $this->assertSame(600.0, $rows['Cover']['cost']);
        $this->assertSame(1500.0, $rows['Cover']['selling']);

        $products = new ProductReport;
        $this->assertSame($products->totalCostValue(), $report->totals()['cost']);
        $this->assertSame($products->totalStockValue(), $report->totals()['selling']);
        $this->assertNotNull($cover);
    }

    public function test_category_subtotals_and_low_and_out_of_stock(): void
    {
        $this->batch($this->product('Phone A', 'mobile', 10000), 10, 8000, 10000);
        $this->batch($this->product('Phone B', 'mobile', 20000), 2, 15000, 20000);
        $this->product('Cover', 'accessory', 500, 200, 0);
        $this->product('Old', 'accessory', 500, 200, 0)->forceFill(['archived_at' => now()])->save();

        $report = new StockReport;
        $this->assertSame(3, $report->totals()['products']); // archived left out
        $this->assertSame(1, $report->totals()['low']);
        $this->assertSame(1, $report->totals()['out']);

        $categories = collect($report->categoryTotals())->keyBy('category');
        $this->assertSame(2, $categories[(new Product(['type' => 'mobile']))->typeLabel()]['products']);
        $this->assertSame(110000.0, $categories[(new Product(['type' => 'mobile']))->typeLabel()]['cost']);

        $this->assertSame(['Phone B'], array_column((new StockReport(level: StockLevel::Low))->rows(), 'name'));
        $this->assertSame(['Cover'], array_column((new StockReport(level: StockLevel::Out))->rows(), 'name'));
        $this->assertSame(['Cover'], array_column((new StockReport(category: 'accessory'))->rows(), 'name'));
        $this->assertSame(['Phone A'], array_column((new StockReport(search: 'Phone A'))->rows(), 'name'));
    }

    public function test_the_screen_filters_and_exports_both_tables_and_needs_products_access(): void
    {
        $this->batch($this->product('Phone', 'mobile', 10000), 1, 8000, 10000);

        $this->get(route('reports.stock'))->assertOk()->assertSee('Stock in Hand')->assertSee('Rs 8,000.00')->assertSee('Low stock');
        Volt::test('reports.stock')
            ->set('level', 'out')->assertSee('No products match')
            ->set('level', '')->call('exportExcel')->assertFileDownloaded()->call('exportPdf')->assertFileDownloaded();

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['reports', 'sales']]);
        $counter = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);
        $this->actingAs($counter)->get(route('reports.stock'))->assertForbidden();
    }
}
