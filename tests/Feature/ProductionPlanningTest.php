<?php

namespace Tests\Feature;

use App\Actions\ProductionPlans;
use App\Actions\ProductionRuns;
use App\Actions\PurchaseSuggestions;
use App\Actions\Recipes;
use App\Actions\WorkOrders;
use App\Enums\BusinessGroup;
use App\Enums\RecipeOwner;
use App\Models\Plan;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\StockMovement;
use App\Models\WorkOrder;
use App\Support\BillOfMaterials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Parts planned down every level (manufacturer round E1): bills of materials
 * that never go round in a circle or too deep, what is short after stock and
 * what is coming, the orders planned for it, each order keeping the bill it
 * was planned with, and costing left exactly as it was.
 *
 * An almirah takes 2 doors, 5 kg steel and a carton; a door takes 6 kg steel,
 * 0.25 litre paint and a lock; a lock takes 1 kg steel. In stock: steel 100
 * kg, paint 20 litre, cartons 50.
 */
class ProductionPlanningTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private Product $door;

    private Product $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        $this->door = $this->part('Door');
        $this->lock = $this->part('Lock');
        $this->bill($this->almirah, [[$this->door, 2], [$this->steel, 5], [$this->carton, 1]]);
        $this->bill($this->door, [[$this->steel, 6], [$this->paint, 0.25], [$this->lock, 1]]);
        $this->bill($this->lock, [[$this->steel, 1]]);
    }

    private function part(string $name): Product
    {
        return Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => $name, 'price' => 0, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Finished goods']]);
    }

    private function bill(Product $product, array $takes): void
    {
        Recipes::save($this->shop->id, RecipeOwner::Product, $product->id, array_map(fn (array $row) => ['product_id' => $row[0]->id, 'quantity' => $row[1]], $takes));
    }

    private function refusedBill(Product $product, array $takes, string $key = 'recipe.0.product_id'): void
    {
        try {
            $this->bill($product, $takes);
            $this->fail('That bill should be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    /** @return array<string, array{0: float, 1: float, 2: float}> name => needed, to make, to buy */
    private function plan(int $quantity, ?WorkOrder $order = null): array
    {
        return collect(ProductionPlans::explode($this->shop->fresh(), $this->almirah, $quantity, $order))
            ->mapWithKeys(fn (array $row) => [$row['product']->name => [(float) $row['needed'], (float) $row['make'], (float) $row['buy']]])->sortKeys()->all();
    }

    public function test_a_plan_goes_down_every_level_and_nets_each_material_once(): void
    {
        // 10 almirahs: 20 doors, 20 locks; steel 50 + 120 + 20 = 190 less 100.
        $this->assertSame(['Carton' => [10.0, 0.0, 0.0], 'Door' => [20.0, 20.0, 0.0], 'Lock' => [20.0, 20.0, 0.0], 'Paint' => [5.0, 0.0, 0.0], 'Steel sheet' => [190.0, 0.0, 90.0]], $this->plan(10));
        $this->assertSame([0, 0], [WorkOrder::count(), StockMovement::where('kind', 'material_issued')->count()], 'Only worked out.');

        // 8 doors on the shelf: 12 to make, and only their locks and steel.
        $this->door->update(['stock_quantity' => 8]);
        $plan = $this->plan(10);
        $this->assertSame([[20.0, 12.0, 0.0], [12.0, 12.0, 0.0], [134.0, 0.0, 34.0]], [$plan['Door'], $plan['Lock'], $plan['Steel sheet']]);

        // Enough doors: nothing under them is needed.
        $this->door->update(['stock_quantity' => 20]);
        $this->assertSame(['Carton', 'Door', 'Steel sheet'], array_keys($this->plan(10)));
    }

    public function test_planning_makes_an_order_for_each_part_and_never_twice(): void
    {
        $order = ProductionPlans::plan($this->shop, $this->almirah, 10, null, ['due_on' => '2027-01-20', 'planned_start' => '2027-01-10', 'priority' => 'high'], $this->owner->id);
        $parts = $order->parts()->with('product')->get();
        $this->assertSame([['Door', 20.0, '2027-01-10', 'high'], ['Lock', 20.0, '2027-01-10', 'high']], $parts->map(fn ($p) => [$p->product->name, (float) $p->quantity, $p->due_on->toDateString(), $p->priority->value])->all());
        $this->assertSame(100.0, (float) $this->steel->fresh()->stock_quantity, 'Planning moves nothing.');

        // Its parts are coming now, so nothing more to make; the steel all three still need is on the buying list.
        $this->assertSame([[20.0, 0.0, 0.0], [50.0, 0.0, 50.0]], [$this->plan(10, $order)['Door'], $this->plan(10, $order)['Steel sheet']]);
        $steel = PurchaseSuggestions::for($this->shop->fresh())->first(fn ($row) => $row->product->id === $this->steel->id);
        $this->assertSame([190, true], [$steel->demand(), $steel->isShort()]);

        try {
            ProductionPlans::plan($this->shop, $this->almirah, 10, $order, [], $this->owner->id);
            $this->fail('Nothing is short, so nothing to plan.');
        } catch (ValidationException) {
            $this->assertSame(3, WorkOrder::count());
        }

        // Another almirah order finds none of those doors free.
        $this->assertSame([2.0, 2.0, 0.0], $this->plan(1)['Door']);
    }

    public function test_each_order_takes_one_level_at_its_own_cost(): void
    {
        ProductionRuns::setConversionCost($this->door, 100);
        $order = ProductionPlans::plan($this->shop, $this->almirah, 1, null, [], $this->owner->id);
        [$doors, $locks] = $order->parts()->get()->all();

        // Lock Rs 300; door 6 kg (1,800) + paint (375) + lock (300) + Rs 100; almirah 2 doors + 5 kg (1,500) + carton 80.
        foreach ([[$locks, 2, 300.0], [$doors, 2, 2575.0], [$order, 1, 6730.0]] as [$each, $units, $cost]) {
            WorkOrders::issue($each, $units, '2026-12-10', $this->owner->id);
            $run = WorkOrders::complete($each->fresh(), $units, 0, [], '2026-12-10', null, true, 0, null, $this->owner->id);
            $this->assertSame($cost, (float) $run->batch->cost_price);
        }

        $this->assertSame([81.0, 0.0, 1.0], [(float) $this->steel->fresh()->stock_quantity, (float) $this->door->fresh()->stock_quantity, (float) $this->almirah->fresh()->stock_quantity]);
    }

    public function test_an_order_keeps_the_bill_it_was_planned_with(): void
    {
        $order = WorkOrders::create($this->shop->id, $this->lock->id, 10, null, null, null, $this->owner->id);
        $old = WorkOrders::create($this->shop->id, $this->lock->id, 1, null, null, null, $this->owner->id);
        $old->forceFill(['recipe' => null])->save();
        $this->bill($this->lock, [[$this->steel, 3]]);

        $this->assertSame([$this->steel->id => 1], WorkOrders::perUnit($order->fresh()));
        $this->assertSame([$this->steel->id => 3], WorkOrders::perUnit($old->fresh()), 'From before bills were kept.');
        $this->assertSame([true, false], [WorkOrders::recipeChanged($order->fresh()), WorkOrders::recipeChanged($old->fresh())]);
        WorkOrders::issue($order, 5, '2026-12-10', $this->owner->id);
        $this->assertSame(95.0, (float) $this->steel->fresh()->stock_quantity);
        $run = WorkOrders::complete($order->fresh(), 2, 0, [], '2026-12-10', null, false, 0, null, $this->owner->id);
        $this->assertSame(600.0, (float) $run->total_cost);
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('data-recipe-changed', false)->assertDontSee('wire:click="useCurrentRecipe"', false);

        $next = WorkOrders::create($this->shop->id, $this->lock->id, 1, null, null, null, $this->owner->id);
        $this->bill($this->lock, [[$this->steel, 4]]);
        Volt::test('work-orders.show', ['workOrder' => $next])->assertSee('Use the new one')->call('useCurrentRecipe')->assertDontSee('Use the new one');
        $this->assertSame([$this->steel->id => 4], WorkOrders::perUnit($next->fresh()));

        $this->expectException(ValidationException::class);
        WorkOrders::useCurrentRecipe($order->fresh());
    }

    public function test_a_bill_never_goes_round_in_a_circle_or_too_deep(): void
    {
        $this->refusedBill($this->lock, [[$this->door, 1]]);
        $this->refusedBill($this->lock, [[$this->steel, 1], [$this->almirah, 1]], 'recipe.1.product_id');
        $this->assertSame([$this->steel->id => 1], Recipes::perUnit($this->lock), 'The old bill stands.');

        // The almirah is 3 levels (door, lock, steel). Seven more on top make 10; one more is too deep, from either end.
        $top = $this->almirah;
        for ($i = 4; $i <= BillOfMaterials::MAX_LEVELS; $i++) {
            $next = $this->part('Set '.$i);
            $this->bill($next, [[$top, 1]]);
            $top = $next;
        }
        $this->refusedBill($this->part('Too deep'), [[$top, 1]]);
        $this->bill($wire = $this->part('Wire'), [[$this->carton, 1]]);
        $this->refusedBill($this->lock, [[$wire, 1]]);
        $this->assertCount(12, ProductionPlans::explode($this->shop, $top, 1));

        // A circle already in the records is named, never followed for ever.
        RecipeLine::create(['shop_id' => $this->shop->id, 'recipeable_type' => RecipeOwner::Product, 'recipeable_id' => $this->lock->id, 'product_id' => $this->door->id, 'quantity' => 1]);
        $this->expectExceptionMessage('go round in a circle');
        ProductionPlans::explode($this->shop, $this->almirah, 1);
    }

    public function test_a_bakery_is_left_as_it_was(): void
    {
        $this->shop->update(['business_category' => 'bakery']);
        $this->bill($this->lock, [[$this->door, 1]]);
        $this->assertSame([$this->door->id => 1], Recipes::perUnit($this->lock));
    }

    public function test_the_plan_screen(): void
    {
        $page = Volt::test('work-orders.plan')->assertSee('What will it take?')
            ->set('productId', (string) $this->almirah->id)->set('quantity', '10')
            ->assertSeeInOrder(['Door', 'Make 20', 'Lock', 'Make 20', 'Steel sheet', 'Buy 90 kg'])->assertSee('Plan 3 work orders');
        $page->set('quantity', '1.5')->call('plan')->assertHasErrors('quantity');
        $page->set('quantity', '10')->set('plannedStart', '2027-01-10')->set('plannedFinish', '2027-01-05')->call('plan')->assertHasErrors('plannedFinish');
        $this->assertSame(0, WorkOrder::count());
        $page->set('plannedFinish', '2027-01-15')->call('plan')->assertHasNoErrors()->assertRedirect(route('work-orders.show', WorkOrder::whereNull('parent_id')->sole()));

        $order = WorkOrder::whereNull('parent_id')->sole();
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('Its parts:')->assertSee('MO-0002')->assertSee('Plan its parts');
        $this->get(route('work-orders.plan', ['order' => $order->id]))->assertOk()->assertSee('still to be issued')->assertDontSee('data-plan>', false);
        $this->get(route('work-orders.plan', ['product' => $this->almirah->id, 'quantity' => 1]))->assertOk()->assertSee('data-plan-rows', false);
    }

    public function test_it_is_only_for_plans_that_include_it(): void
    {
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'Factory', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:production_planning' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);
        $this->actingAs($this->owner->fresh());
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 1, null, null, null, $this->owner->id);

        $this->get(route('work-orders.plan'))->assertNotFound();
        $this->get(route('work-orders.index'))->assertOk()->assertDontSee('data-plan-production', false)->assertDontSee("show', 'calendar'", false)->assertSee('Completed &amp; cancelled', false);
        $this->get(route('work-orders.show', $order))->assertOk()->assertDontSee('data-plan-parts', false)->assertDontSee('data-edit-schedule', false);
        Volt::test('work-orders.show', ['workOrder' => $order])->call('saveSchedule')->assertStatus(404);
    }
}
