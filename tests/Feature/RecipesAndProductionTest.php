<?php

namespace Tests\Feature;

use App\Actions\CakeOrders;
use App\Actions\CancelSale;
use App\Actions\CancelStockIn;
use App\Actions\CreateSale;
use App\Actions\CustomerDeposits;
use App\Actions\FoodOrders;
use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Enums\CakeOrderStatus;
use App\Enums\RecipeOwner;
use App\Enums\RecordStatus;
use App\Models\CakeOrder;
use App\Models\Customer;
use App\Models\FoodIngredientUse;
use App\Models\Product;
use App\Models\StockIn;
use App\ReportQueries\FoodReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** Recipes taking stock (with shortfalls that never block), bakery production into dated batches, and cake pre-orders with an advance. */
class RecipesAndProductionTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('bakery');
    }

    protected function billOne(int $menuItemId, int $quantity, array $options = []): \App\Models\Sale
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $menuItemId, $quantity, $options);

        return FoodOrders::bill($order, [['quantities' => [$line->id => $quantity], 'payment_method' => 'cash']], $this->owner->id)[0];
    }

    public function test_a_deal_takes_its_parts_recipes_and_an_add_on_takes_its_own(): void
    {
        $this->assertSame([$this->chicken->id => 0.3, $this->bun->id => 2], Recipes::needsFor($this->deal, [], 1));
        $this->assertSame([$this->chicken->id => 0.45, $this->bun->id => 3, $this->cheese->id => 0.15], Recipes::needsFor($this->zinger, $this->optionIds('Extra cheese'), 3));
    }

    public function test_short_stock_never_blocks_the_bill_and_the_shortfall_is_valued_at_the_last_cost(): void
    {
        \App\Actions\CreateStockWriteOff::handle($this->chicken->fresh(), 9.9, \App\Enums\WriteOffReason::Wastage, null, $this->owner->id, '2026-11-10');

        $sale = $this->billOne($this->zinger->id, 1, [$this->regular()]);

        $this->assertSame(0.0, (float) $this->chicken->fresh()->stock_quantity, 'What was there was taken.');
        $short = FoodIngredientUse::where('sale_id', $sale->id)->where('shortfall', true)->sole();
        $this->assertSame([0.05, 800.0], [(float) $short->quantity, (float) $short->cost_price]);
        // 0.1 kg chicken (80) and a bun (20) really left stock; the 0.05 kg short is not in the bill's cost.
        $this->assertSame(100.0, (float) $sale->items()->sole()->line_cost);

        $cost = (new FoodReport($this->shop->id, '2026-11-01', '2026-11-30'))->foodCost();
        $this->assertSame(['sales' => 600.0, 'cost' => 100.0, 'shortfall' => 40.0, 'percent' => 23.3], $cost);
    }

    public function test_many_small_draws_keep_the_line_costs_equal_to_what_left_the_batches(): void
    {
        $before = $this->batchValue($this->chicken->id);
        $total = 0.0;

        foreach (range(1, 7) as $i) {
            $total += (float) $this->billOne($this->zinger->id, 1, [$this->regular()])->items()->sole()->line_cost;
        }

        $this->assertSame(round($before - $this->batchValue($this->chicken->id) + 7 * 20, 2), round($total, 2));
    }

    public function test_production_makes_a_dated_batch_costed_from_its_recipe(): void
    {
        $cake = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Chocolate cake', 'price' => 1500, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Bakery']]);
        Recipes::save($this->shop->id, RecipeOwner::Product, $cake->id, [['product_id' => $this->cheese->id, 'quantity' => 0.2], ['product_id' => $this->bun->id, 'quantity' => 1]]);

        $run = ProductionRuns::record($this->shop->id, $cake->id, 5, '2026-11-10', '2026-11-13', null, $this->owner->id);

        // 5 × (0.2 kg × 2,000 + 20) = 2,100.
        $this->assertSame(2100.0, (float) $run->total_cost);
        $batch = StockIn::where('production_run_id', $run->id)->sole();
        $this->assertSame([5.0, 420.0, '2026-11-13', null], [(float) $batch->quantity_remaining, (float) $batch->cost_price, $batch->expiry_date->toDateString(), $batch->vendor_id]);
        $this->assertSame(5.0, (float) $cake->fresh()->stock_quantity);
        $this->assertSame(1.0, (float) $this->cheese->fresh()->stock_quantity);

        // Its batch can't be cancelled from Stock In: production undoes it.
        try {
            CancelStockIn::handle($batch, $this->owner->id, 'x');
            $this->fail('A production batch was cancelled as a stock-in.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Production', collect($e->errors())->flatten()->first());
        }

        ProductionRuns::cancel($run, null, $this->owner->id);
        $this->assertSame([0.0, 2.0, 100.0], [(float) $cake->fresh()->stock_quantity, (float) $this->cheese->fresh()->stock_quantity, (float) $this->bun->fresh()->stock_quantity]);
        $this->assertSame(RecordStatus::Cancelled, $batch->fresh()->status);
    }

    public function test_a_production_run_with_some_sold_cant_be_undone(): void
    {
        $cake = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Rusk', 'price' => 200, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Bakery']]);
        Recipes::save($this->shop->id, RecipeOwner::Product, $cake->id, [['product_id' => $this->bun->id, 'quantity' => 1]]);
        $run = ProductionRuns::record($this->shop->id, $cake->id, 3, '2026-11-10', null, null, $this->owner->id);
        CreateSale::handle([['product_id' => $cake->id, 'quantity' => 1, 'discount' => 0]], 0, null, $this->owner->id, '2026-11-10', 200, $this->shop->id, [], 'cash');

        $this->expectException(ValidationException::class);
        ProductionRuns::cancel($run, null, $this->owner->id);
    }

    public function test_production_needs_a_recipe(): void
    {
        $this->expectException(ValidationException::class);
        ProductionRuns::record($this->shop->id, $this->drink->id, 1, '2026-11-10', null, null, $this->owner->id);
    }

    public function test_a_cake_order_holds_its_advance_and_collecting_it_spends_it(): void
    {
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001112223']);
        $order = CakeOrders::book($this->shop, ['customer_id' => $customer->id, 'size' => '2 pound', 'flavour' => 'Chocolate', 'message' => 'Happy Birthday', 'pickup_at' => '2026-11-12 17:00', 'price' => 3000, 'deposit' => 1000], $this->owner->id);

        $this->assertSame('CK-0001', $order->reference());
        $this->assertSame(1000.0, CustomerDeposits::heldFor($customer->id));

        $sale = CakeOrders::collect($order, 'cash', null, null, $this->owner->id);

        $this->assertSame([3000.0, 3000.0, 0.0], [(float) $sale->total, $sale->amountPaid(), $sale->amountDue()]);
        $this->assertSame(CakeOrderStatus::Collected, $order->fresh()->status);
        $this->assertSame(0.0, CustomerDeposits::heldFor($customer->id));

        CancelSale::handle($sale, $this->owner->id, 'Wrong cake');
        $this->assertSame(CakeOrderStatus::Ready, $order->fresh()->status);
        $this->assertSame(1000.0, CustomerDeposits::heldFor($customer->id), 'The advance is held again.');
    }

    public function test_a_cake_order_is_checked(): void
    {
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001112223']);

        try {
            CakeOrders::book($this->shop, ['customer_id' => $customer->id, 'size' => '1 kg', 'flavour' => 'Vanilla', 'pickup_at' => '2026-11-12 17:00', 'price' => 1000, 'deposit' => 2000], $this->owner->id);
            $this->fail('An advance above the price was taken.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }

        $this->assertSame(0, CakeOrder::count());
    }

    protected function batchValue(int $productId): float
    {
        return round(StockIn::where('product_id', $productId)->where('status', '!=', 'cancelled')->get()->sum(fn ($b) => \App\Support\Quantity::money($b->cost_price, $b->quantity_remaining)), 2);
    }
}
