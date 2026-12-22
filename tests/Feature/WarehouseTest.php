<?php

namespace Tests\Feature;

use App\Actions\Bins;
use App\Actions\BranchLevels;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\PurchaseSuggestions;
use App\Actions\Recipes;
use App\Actions\SalesOrders;
use App\Actions\StockAdjustments;
use App\Actions\StockTransfers;
use App\Actions\WorkOrders;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\RecipeOwner;
use App\Enums\WriteOffReason;
use App\Models\BinStock;
use App\Models\Branch;
use App\Models\Plan;
use App\Models\Product;
use App\Models\StockLocation;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\CompanyPlanRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Warehouse bins: stock put away into bins and moved between them, bins kept
 * to what is left after every movement that takes stock (No bin first, then
 * bins by code), pick lists in the same order, per-branch reorder levels, and
 * the tool kept to its plan row and to manufacturers and importers.
 *
 * Steel sheet: 100 kg in stock at Rs 300.
 */
class WarehouseTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
    }

    private function bin(string $code, ?int $branchId = null): StockLocation
    {
        return Bins::saveLocation($this->shop->id, $branchId ?? Bins::workingBranchId($this->shop->id), null, $code, null);
    }

    /** @return array<string, float> bin code => what it holds of $product */
    private function binned(Product $product): array
    {
        return Bins::bins($product, null)->mapWithKeys(fn (BinStock $bin) => [$bin->location->code => (float) $bin->quantity])->all();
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

    public function test_bins_take_part_of_the_stock_and_the_rest_is_in_no_bin(): void
    {
        $a = $this->bin(' a-01 ');
        $b = $this->bin('B-01');
        $this->assertSame('A-01', $a->code);
        $this->assertStringContainsString('already a bin A-01', $this->refusal(fn () => $this->bin('A-01')));

        Bins::putAway($a, $this->steel, 30);
        Bins::putAway($b, $this->steel, 50);
        $this->assertStringContainsString('Only 20 kg', $this->refusal(fn () => Bins::putAway($a, $this->steel, 21)));
        $this->assertEquals(20, Bins::unbinned($this->steel, Bins::workingBranchId($this->shop->id)));

        Bins::move($a, $b, $this->steel, 10);
        Bins::move($b, null, $this->steel, 5);
        $this->assertSame(['A-01' => 20.0, 'B-01' => 55.0], $this->binned($this->steel));
        $this->assertEquals(100, $this->steel->fresh()->stock_quantity);

        $this->assertStringContainsString('Empty A-01 first', $this->refusal(fn () => Bins::archive($a)));
        Bins::move($a, null, $this->steel, 20);
        Bins::archive($a->fresh());
        $this->assertNotNull($a->fresh()->archived_at);
    }

    public function test_stock_leaves_no_bin_first_then_bins_by_code(): void
    {
        $b = $this->bin('B-01');
        $a = $this->bin('A-01');
        Bins::putAway($b, $this->steel, 40);
        Bins::putAway($a, $this->steel, 40);

        $this->assertSame(
            [[null, 20.0], ['A-01', 40.0], ['B-01', 5.0]],
            collect(Bins::pickList($this->shop->id, Bins::workingBranchId($this->shop->id), [$this->steel->id => 65])[0]['from'])
                ->map(fn (array $place) => [$place['bin']?->code, (float) $place['quantity']])->all(),
        );

        StockAdjustments::adjust($this->steel->fresh(), -30, WriteOffReason::Damaged, null, null, $this->owner->id);
        $this->assertSame(['A-01' => 30.0, 'B-01' => 40.0], $this->binned($this->steel));

        CreateSale::handle(lines: [['product_id' => $this->steel->id, 'quantity' => 35, 'discount' => 0.0, 'custom_price' => 300]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: now()->toDateString(), amountPaid: 0, paymentMethod: 'cash');
        $this->assertSame(['B-01' => 35.0], $this->binned($this->steel));

        CreateStockIn::handle([['product_id' => $this->steel->id, 'quantity' => 10, 'cost_price' => 300, 'selling_price' => 0]], $this->vendor->id, 'paid', null, '2026-12-10', null, $this->owner->id);
        $this->assertSame(['B-01' => 35.0], $this->binned($this->steel), 'Stock coming in lands in No bin');
        $this->assertEquals(10, Bins::unbinned($this->steel->fresh(), Bins::workingBranchId($this->shop->id)));
    }

    public function test_issuing_a_work_order_and_delivering_an_order_settle_the_bins_by_themselves(): void
    {
        $a = $this->bin('A-01');
        Bins::putAway($a, $this->steel, 100);
        Bins::putAway($a, $this->paint, 20);
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 30], ['product_id' => $this->paint->id, 'quantity' => 1]]);
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 2, null, null, null, $this->owner->id);

        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('data-pick-list', false)->assertSee('A-01');
        WorkOrders::issue($order, 2, '2026-12-10', $this->owner->id);
        $this->assertSame(['A-01' => 40.0], $this->binned($this->steel));
        $this->assertSame(['A-01' => 18.0], $this->binned($this->paint));
        $this->get(route('work-orders.show', $order->fresh()))->assertOk()->assertDontSee('data-pick-list', false);

        $salesOrder = SalesOrders::save(null, $this->client->id, [['product_id' => $this->paint->id, 'quantity' => 8, 'unit_price' => 2000]], null, null, null, $this->owner->id);
        $this->get(route('sales-orders.show', $salesOrder))->assertOk()->assertSee('data-pick-list', false);
        SalesOrders::deliver($salesOrder, [$salesOrder->lines()->first()->id => 8], 0, null, null, $this->owner->id);
        $this->assertSame(['A-01' => 10.0], $this->binned($this->paint));
    }

    public function test_with_stock_per_branch_bins_follow_their_own_branch(): void
    {
        $this->openCompany('manufacturer', ['branch_stock_enabled' => true]);
        $main = BranchContext::current()->mainBranchIdFor($this->shop->id);
        $mall = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
        $atMain = $this->bin('A-01', $main);
        $atMall = $this->bin('A-01', $mall->id);

        Bins::putAway($atMain, $this->steel, 60);
        $this->assertStringContainsString('in no bin here', $this->refusal(fn () => Bins::putAway($atMall, $this->steel, 1)));
        $this->assertStringContainsString('another branch', $this->refusal(fn () => Bins::move($atMain, $atMall, $this->steel, 1)));

        $transfer = StockTransfers::draft($this->shop->id, $main, $mall->id, [['product_id' => $this->steel->id, 'quantity' => 70]], null, $this->owner->id);
        StockTransfers::send($transfer, $this->owner->id);
        $this->assertSame(30.0, (float) BinStock::where('stock_location_id', $atMain->id)->value('quantity'));
        $this->assertEquals(30, BranchStock::held($this->steel, $main));
    }

    public function test_reorder_levels_top_up_to_a_figure_and_per_branch_levels_say_what_main_should_send(): void
    {
        $this->assertStringContainsString('more than its reorder level', $this->refusal(fn () => PurchaseSuggestions::setReorder($this->paint, 30, null, 25)));
        PurchaseSuggestions::setReorder($this->paint, 30, $this->vendor->id, 50);
        $line = PurchaseSuggestions::for($this->shop->fresh(), [$this->paint->id])->sole();
        $this->assertEquals(30, $line->suggested, 'Fills 20 up to 50');

        $this->openCompany('manufacturer', ['branch_stock_enabled' => true]);
        $main = BranchContext::current()->mainBranchIdFor($this->shop->id);
        $mall = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
        BranchLevels::save($this->steel, $mall->id, 10, 25);
        BranchLevels::save($this->paint, $mall->id, 2, '');

        $due = collect(BranchLevels::due($this->shop->id, $main))->map(fn (array $row) => [$row['level']->product->name, (float) $row['send'], (float) $row['atMain']])->sortBy(0)->values()->all();
        $this->assertSame([['Paint', 4.0, 20.0], ['Steel sheet', 25.0, 100.0]], $due);

        $this->get(route('warehouse.levels'))->assertOk()->assertSee('Steel sheet');
        BranchLevels::save($this->steel, $mall->id, '', '');
        $this->assertCount(1, BranchLevels::due($this->shop->id, $main));
    }

    public function test_the_screens(): void
    {
        $a = $this->bin('A-01');
        Bins::putAway($a, $this->steel, 30);

        $this->get(route('dashboard'))->assertSee(route('warehouse.index'), false);
        $this->get(route('warehouse.index'))->assertOk()->assertSee('A-01');
        $this->get(route('warehouse.bin', $a))->assertOk()->assertSee('Steel sheet')->assertSee('Paint');
        $this->get(route('products.show', $this->steel))->assertOk()->assertSee('data-product-bins', false)->assertSee('A-01');
        $this->get(route('warehouse.levels'))->assertNotFound();

        Volt::test('warehouse.index')->call('openForm')->set('code', 'b-02')->call('save')->assertHasNoErrors();
        $this->assertTrue(StockLocation::where('code', 'B-02')->exists());
        Volt::test('warehouse.bin', ['location' => $a])->set('productId', (string) $this->paint->id)->set('quantity', '5')->call('putAway')->assertHasNoErrors();
        $this->assertSame(['A-01' => 5.0], $this->binned($this->paint));
    }

    public function test_it_is_only_for_plans_that_include_it_and_only_for_factories_and_importers(): void
    {
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'Factory', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:warehouse' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);
        $this->actingAs($this->owner->fresh());
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 5]]);
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 1, null, null, null, $this->owner->id);

        $this->get(route('warehouse.index'))->assertNotFound();
        $this->get(route('warehouse.counts'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('warehouse.index'), false);
        $this->get(route('products.show', $this->steel))->assertOk()->assertDontSee('data-product-bins', false);
        $this->get(route('work-orders.show', $order))->assertOk()->assertDontSee('data-pick-list', false);

        $this->openCompany('trading_company');
        $this->assertTrue($this->shop->usesTool(CompanyTool::Warehouse));
        $this->openCompany('agency');
        $this->assertFalse($this->shop->usesTool(CompanyTool::Warehouse));
        $this->get(route('warehouse.index'))->assertNotFound();
        $this->assertContains(CompanyTool::Warehouse, CompanyPlanRows::TICKED_BY_HAND);
    }

    public function test_the_migration_unticks_it_on_the_company_plans_there_were(): void
    {
        $row = fn (string $group, array $flags) => DB::table('plans')->insertGetId(['business_group' => $group, 'name' => $group.uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => json_encode($flags), 'trial_days' => 0, 'is_active' => 1]);
        $old = $row('company', ['tool:work_orders' => true]);
        $food = $row('food', ['tool:tables' => true]);

        CompanyPlanRows::untick('tool:warehouse');

        $flags = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true);
        $this->assertEquals(['tool:work_orders' => true, 'tool:warehouse' => false], $flags($old));
        $this->assertSame(['tool:tables' => true], $flags($food));
    }
}
