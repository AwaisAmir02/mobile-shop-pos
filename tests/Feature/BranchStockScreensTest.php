<?php

namespace Tests\Feature;

use App\Actions\CreateStockIn;
use App\Actions\StockTransfers;
use App\Enums\StockLevel;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockIn;
use App\ReportQueries\ExpiryReport;
use App\ReportQueries\ProductReport;
use App\ReportQueries\StockReport;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B3: with stock kept per branch, what the screens and reports show
 * follows the branch switcher (BranchStock::viewingPool()): a branch picked
 * shows that branch's stock, "All branches" the shop's. Adjusting stock counts
 * the branch being worked at (sellingPool()). The product page breaks the
 * stock down by branch, with anything on its way between them.
 */
class BranchStockScreensTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected int $main;

    protected Branch $mall;

    protected Product $tea;

    protected Product $coffee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop(['branch_stock_enabled' => true]);
        $this->main = BranchContext::current()->mainBranchIdFor($this->theShop->id);
        $this->mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();

        // Tea: 15 at Main (10 at 60, 5 at 65), 3 at Mall (at 70). Coffee: 4 at Main only (at 50).
        $this->tea = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->coffee = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Coffee', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->receiveAt($this->main, $this->tea, 10, 60, '2026-11-01');
        $this->receiveAt($this->main, $this->tea, 5, 65, '2026-11-20');
        $this->receiveAt($this->mall->id, $this->tea, 3, 70, '2026-11-25');
        $this->receiveAt($this->main, $this->coffee, 4, 50, '2026-11-02');
    }

    protected function receiveAt(int $branchId, Product $product, mixed $quantity, float $cost, string $date): StockIn
    {
        return CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 120.0]], null, 'paid', null, $date, null, auth()->id(), $branchId)->first();
    }

    protected function lookAt(?int $branchId): void
    {
        BranchContext::current()->select($branchId);
    }

    /** @return array<string, array{quantity: string, cost: float, level: StockLevel}> */
    protected function stockRows(?StockLevel $level = null): array
    {
        return collect((new StockReport(level: $level))->rows())->mapWithKeys(fn (array $row) => [$row['name'] => [
            'quantity' => $row['quantity'], 'cost' => $row['cost'], 'level' => $row['level'],
        ]])->all();
    }

    public function test_a_products_stock_label_and_level_follow_the_switcher(): void
    {
        $this->lookAt(null);
        $this->assertSame(['18', '4'], [$this->tea->fresh()->stockLabel(), $this->coffee->fresh()->stockLabel()]);
        $this->assertSame([StockLevel::InStock, StockLevel::Low], [StockLevel::of($this->tea->fresh()), StockLevel::of($this->coffee->fresh())]);

        $this->lookAt($this->mall->id);
        $this->assertSame(['3', '0'], [$this->tea->fresh()->stockLabel(), $this->coffee->fresh()->stockLabel()]);
        $this->assertSame([StockLevel::Low, StockLevel::Out], [StockLevel::of($this->tea->fresh()), StockLevel::of($this->coffee->fresh())]);

        $this->lookAt($this->main);
        $this->assertSame('15', $this->tea->fresh()->stockLabel());

        // Loaded in the list's own query, the same figure.
        $this->lookAt($this->mall->id);
        $this->assertSame(3, Product::query()->withHeldAt(BranchStock::viewingPool($this->theShop->id))->findOrFail($this->tea->id)->stockHere());

        // One stock for the shop: the shop's, whichever branch is picked.
        $this->theShop->update(['branch_stock_enabled' => false]);
        $this->assertSame(['18', '4'], [$this->tea->fresh()->stockLabel(), $this->coffee->fresh()->stockLabel()]);
    }

    public function test_the_products_list_shows_the_picked_branchs_stock(): void
    {
        $this->lookAt($this->mall->id);
        Livewire::test('products.index')->assertSee('Low · 3')->assertSee('Out of stock')->assertDontSee('18 in stock');

        $this->lookAt(null);
        Livewire::test('products.index')->assertSee('18 in stock')->assertSee('Low · 4');
    }

    public function test_the_stock_in_hand_report_counts_and_values_the_picked_branch(): void
    {
        $this->lookAt(null);
        $this->assertSame([
            'Coffee' => ['quantity' => '4', 'cost' => 200.0, 'level' => StockLevel::Low],
            'Loose Tea' => ['quantity' => '18', 'cost' => 1135.0, 'level' => StockLevel::InStock],
        ], $this->stockRows());
        $this->assertSame(['Coffee'], array_keys($this->stockRows(StockLevel::Low)));

        $this->lookAt($this->mall->id);
        $this->assertSame([
            'Coffee' => ['quantity' => '0', 'cost' => 0.0, 'level' => StockLevel::Out],
            'Loose Tea' => ['quantity' => '3', 'cost' => 210.0, 'level' => StockLevel::InStock === StockLevel::of($this->tea->fresh()) ? StockLevel::InStock : StockLevel::Low],
        ], $this->stockRows());
        $this->assertSame(['Loose Tea'], array_keys($this->stockRows(StockLevel::Low)));
        $this->assertSame(['Coffee'], array_keys($this->stockRows(StockLevel::Out)));
        $this->assertStringContainsString('Branch: Mall', (new StockReport)->filtersSummary());

        $this->lookAt($this->main);
        $this->assertSame(['quantity' => '15', 'cost' => 925.0, 'level' => StockLevel::InStock], $this->stockRows()['Loose Tea']);
    }

    public function test_the_products_report_values_the_picked_branch(): void
    {
        $this->lookAt(null);
        $this->assertSame(1335.0, (new ProductReport)->totalCostValue());

        $this->lookAt($this->mall->id);
        $this->assertSame([210.0, 360.0], [(new ProductReport)->totalCostValue(), (new ProductReport)->totalStockValue()]);

        $this->lookAt($this->main);
        $this->assertSame(1125.0, (new ProductReport)->totalCostValue());
    }

    public function test_the_expiry_report_lists_the_picked_branchs_batches(): void
    {
        StockIn::query()->update(['expiry_date' => now()->addDays(10)->toDateString()]);

        $this->lookAt(null);
        $this->assertCount(4, (new ExpiryReport(30))->expiringSoon());

        $this->lookAt($this->mall->id);
        $soon = (new ExpiryReport(30))->expiringSoon();
        $this->assertSame([[$this->mall->id, 3]], $soon->map(fn (StockIn $batch) => [$batch->branch_id, $batch->quantity_remaining])->all());
    }

    public function test_the_product_page_breaks_the_stock_down_by_branch_with_what_is_on_its_way(): void
    {
        StockTransfers::send(StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [['product_id' => $this->tea->id, 'quantity' => 2]], null, auth()->id()), auth()->id());
        $tea = $this->tea->fresh();

        $this->lookAt(null);
        Livewire::test('products.show', ['product' => $tea])
            ->assertSeeHtml('data-branch-stock-row="Main"')
            ->assertSeeHtml('data-branch-stock-row="in-transit"')
            ->assertSeeInOrder(['Stock by branch', 'Main', '13', 'Mall', '3', 'On its way between branches', '2', 'Whole shop', '18']);

        $this->lookAt($this->mall->id);
        Livewire::test('products.show', ['product' => $tea])->assertSee('At Mall')->assertSeeInOrder(['In stock', '3']);

        $this->lookAt($this->main);
        Livewire::test('products.show', ['product' => $this->coffee->fresh()])->assertDontSeeHtml('data-branch-stock-row="in-transit"');

        // One stock for the shop: no breakdown.
        $this->theShop->update(['branch_stock_enabled' => false]);
        Livewire::test('products.show', ['product' => $tea])->assertDontSeeHtml('data-branch-stock');
    }

    public function test_adjusting_stock_counts_the_branch_being_worked_at(): void
    {
        $this->lookAt($this->mall->id);
        Livewire::test('products.adjust-stock', ['productId' => $this->tea->id])
            ->call('open')
            ->assertSet('count', '3')
            ->assertSee('In stock now at Mall: 3')
            ->set('count', '2')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame([2, 15, 17], [BranchStock::held($this->tea, $this->mall->id), BranchStock::held($this->tea, $this->main), $this->tea->fresh()->stock_quantity]);
    }
}
