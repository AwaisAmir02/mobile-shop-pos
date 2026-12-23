<?php

namespace Tests\Feature;

use App\Actions\FloorPlan;
use App\Actions\FoodOrders;
use App\Actions\FoodSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * The floor plan: tables placed by drag (snapped, kept inside the plan),
 * one plan per area, and Food Orders showing the plan with each table's
 * live status once any table is placed, with the plain list a click away.
 */
class FloorPlanTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
    }

    public function test_positions_snap_to_the_grid_and_stay_inside_the_plan(): void
    {
        FloorPlan::place($this->t1, 31.3, 101);
        $this->assertSame([32.5, 95.0], [$this->t1->fresh()->floor_x, $this->t1->fresh()->floor_y]);

        FloorPlan::place($this->t1, -10, 3);
        $this->assertSame([5.0, 5.0], [$this->t1->fresh()->floor_x, $this->t1->fresh()->floor_y]);

        FloorPlan::unplace($this->t1);
        $this->assertFalse($this->t1->fresh()->isPlaced());
    }

    public function test_a_table_put_on_the_plan_takes_a_free_spot_in_its_own_area(): void
    {
        FloorPlan::placeAtFreeSpot($this->t1);
        FloorPlan::placeAtFreeSpot($this->t2);
        $this->assertNotEquals([$this->t1->fresh()->floor_x, $this->t1->fresh()->floor_y], [$this->t2->fresh()->floor_x, $this->t2->fresh()->floor_y]);

        $roof = FoodSetup::saveTable($this->shop->id, ['name' => 'R1', 'area' => 'Roof']);
        FloorPlan::placeAtFreeSpot($roof);
        $this->assertSame([$this->t1->fresh()->floor_x, $this->t1->fresh()->floor_y], [$roof->fresh()->floor_x, $roof->fresh()->floor_y], 'Another area: the same first spot');
    }

    public function test_the_editor_places_moves_and_takes_off_tables(): void
    {
        $roof = FoodSetup::saveTable($this->shop->id, ['name' => 'R1', 'area' => 'Roof']);

        Livewire::test('food-setup.floor')
            ->assertSee('Put T1 on the plan')
            ->assertDontSee('Put R1 on the plan')
            ->call('putOnPlan', $this->t1->id)
            ->call('place', $this->t1->id, 40, 60)
            ->call('place', $this->t1->id, 'x', 'y')
            ->assertSee('Put T2 on the plan')
            ->set('area', 'Roof')
            ->assertSee('Put R1 on the plan');
        $this->assertSame([40.0, 60.0], [$this->t1->fresh()->floor_x, $this->t1->fresh()->floor_y]);

        Livewire::test('food-setup.floor')->call('takeOff', $this->t1->id);
        $this->assertFalse($this->t1->fresh()->isPlaced());
        $this->get(route('food-setup.floor'))->assertOk()->assertSee('Floor Plan');
        $this->get(route('food-setup.index'))->assertSee('data-arrange-floor', false);
        $this->assertTrue($roof->fresh()->is_active);
    }

    public function test_food_orders_shows_the_plan_with_live_status_once_a_table_is_placed(): void
    {
        $this->get(route('food-orders.index'))->assertOk()->assertDontSee('data-floor-plan', false)->assertDontSee('data-table-view', false);

        FloorPlan::place($this->t1, 30, 40);
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);

        $this->get(route('food-orders.index'))->assertOk()
            ->assertSee('data-floor-plan', false)
            ->assertSee('left: 30%; top: 40%;', false)
            ->assertSee('#'.$order->number)
            ->assertSee('data-unplaced', false)
            ->assertSee('wire:poll.10s', false);

        Livewire::test('food-orders.index')->set('tableView', 'list')->assertDontSee('data-floor-plan', false)->assertSee('data-table-view', false);
    }

    public function test_the_editor_needs_the_tables_tool_and_settings(): void
    {
        $this->shop->update(['business_category' => 'home_kitchen']);
        $this->owner->unsetRelation('shop');
        $this->get(route('food-setup.floor'))->assertNotFound();
    }
}
