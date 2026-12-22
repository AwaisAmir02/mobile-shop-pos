<?php

namespace Tests\Feature;

use App\Actions\Recipes;
use App\Actions\WorkOrders;
use App\Actions\WorkOrderSchedule;
use App\Enums\RecipeOwner;
use App\Enums\WorkOrderPriority;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * The production schedule (manufacturer round E2a): planned dates, priority,
 * what is late, whose materials are in stock, the calendar and the
 * customer's order a work order is for. Today is 10 Dec 2026; an almirah
 * takes 20 kg of steel, and 100 kg is in stock.
 */
class WorkOrderScheduleTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 20]]);
    }

    private function order(int $quantity, array $schedule = [], ?string $dueOn = null): WorkOrder
    {
        return WorkOrders::create($this->shop->id, $this->almirah->id, $quantity, $dueOn, null, null, $this->owner->id, $schedule);
    }

    private function salesOrder(): SalesOrder
    {
        $order = SalesOrder::create(['shop_id' => $this->shop->id, 'customer_id' => $this->client->id, 'order_date' => '2026-12-09', 'delivery_date' => '2026-12-24', 'status' => 'booked', 'estimated_total' => 50000, 'user_id' => $this->owner->id]);

        return $order;
    }

    public function test_it_says_what_is_late_and_why(): void
    {
        $this->assertNull($this->order(1)->lateNote());
        $this->assertSame([null, 'From 12 Dec', 'By 14 Dec', '12 Dec'], array_map(fn (array $dates) => $this->order(1, $dates)->plannedDates(), [[], ['planned_start' => '2026-12-12'], ['planned_finish' => '2026-12-14'], ['planned_start' => '2026-12-12', 'planned_finish' => '2026-12-12']]));
        $this->assertNull($this->order(1, ['planned_start' => '2026-12-10', 'planned_finish' => '2026-12-10'], '2026-12-10')->lateNote(), 'Today is not late.');
        $this->assertSame('Overdue since 09 Dec', $this->order(1, [], '2026-12-09')->lateNote());
        $this->assertSame('Should have finished 08 Dec', $this->order(1, ['planned_finish' => '2026-12-08'], '2026-12-20')->lateNote());
        $this->assertSame('Finishes after it is due', $this->order(1, ['planned_finish' => '2026-12-22'], '2026-12-20')->lateNote());

        $order = $this->order(1, ['planned_start' => '2026-12-07']);
        $this->assertSame('Should have started 07 Dec', $order->lateNote());
        WorkOrders::issue($order, 1, '2026-12-10', $this->owner->id);
        $this->assertNull($order->fresh()->lateNote(), 'It has started.');

        $overdue = $this->order(1, [], '2026-12-01');
        WorkOrders::cancel($overdue, null, $this->owner->id);
        $this->assertNull($overdue->fresh()->lateNote());
    }

    public function test_materials_go_to_the_most_urgent_and_soonest_order_first(): void
    {
        $later = $this->order(3, ['planned_start' => '2026-12-20']);
        $sooner = $this->order(2, ['planned_start' => '2026-12-12']);
        $urgent = $this->order(1, ['priority' => 'urgent', 'planned_start' => '2026-12-30']);
        $this->assertSame([$urgent->id, $sooner->id, $later->id], WorkOrderSchedule::sorted(WorkOrder::all())->pluck('id')->all());

        // 20 kg, then 40, leaving 40 of the 60 the last one needs.
        $short = WorkOrderSchedule::shortages($this->shop->id);
        $this->assertSame([[], [], 20.0], [$short[$urgent->id], $short[$sooner->id], (float) $short[$later->id][0]['short']]);

        // Issued materials have left stock, and a fully issued order needs none.
        WorkOrders::issue($sooner, 2, '2026-12-10', $this->owner->id);
        $short = WorkOrderSchedule::shortages($this->shop->id);
        $this->assertArrayNotHasKey($sooner->id, $short);
        $this->assertSame(20.0, (float) $short[$later->id][0]['short']);

        WorkOrderSchedule::save($later, ['priority' => 'urgent', 'planned_start' => '2026-12-11']);
        $short = WorkOrderSchedule::shortages($this->shop->id);
        $this->assertSame([[], 20.0], [$short[$later->id], (float) $short[$urgent->id][0]['short']]);
    }

    public function test_the_schedule_is_checked_and_only_changes_an_open_order(): void
    {
        $order = $this->order(1);
        $this->assertSame(WorkOrderPriority::Normal, $order->fresh()->priority);

        foreach (['plannedFinish' => ['planned_start' => '2026-12-12', 'planned_finish' => '2026-12-11'], 'plannedStart' => ['planned_start' => 'soon'], 'salesOrderId' => ['sales_order_id' => 999999], 'dueOn' => ['due_on' => 'x']] as $key => $bad) {
            try {
                WorkOrderSchedule::save($order, $bad);
                $this->fail('Should refuse '.$key);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        WorkOrders::cancel($order, null, $this->owner->id);
        $this->expectException(ValidationException::class);
        WorkOrderSchedule::save($order->fresh(), []);
    }

    public function test_the_list_the_calendar_and_the_customers_order(): void
    {
        $sales = $this->salesOrder();
        Volt::test('work-orders.index')->call('openForm')->assertSee($sales->number())
            ->set('productId', (string) $this->almirah->id)->set('quantity', '6')->set('dueOn', '2026-12-09')->set('plannedStart', '2026-12-08')->set('plannedFinish', '2026-12-14')
            ->set('priority', 'urgent')->set('salesOrderId', (string) $sales->id)->call('save')->assertHasNoErrors();
        $undated = $this->order(1);
        $order = WorkOrder::where('priority', 'urgent')->sole();

        $this->get(route('work-orders.index'))->assertOk()->assertSeeInOrder([$order->reference(), 'Urgent', $sales->number(), '08 Dec to 14 Dec', 'Overdue since 09 Dec', '20 kg Steel sheet', $undated->reference()]);
        $calendar = Volt::test('work-orders.index')->set('show', 'calendar')->assertSee('December 2026')->assertSee('No dates yet');
        $days = $calendar->viewData('calendar')['days'];
        $this->assertSame([0, 1, 1, 0], array_map(fn ($day) => $days[$day]['orders']->count(), ['2026-12-07', '2026-12-08', '2026-12-14', '2026-12-15']));
        $this->assertSame(['2026-11-30', '2027-01-03'], [array_key_first($days), array_key_last($days)]);
        $calendar->set('month', '2027-01')->assertSee('January 2027')->assertDontSee('6 Steel almirah');
        $calendar->set('month', 'rubbish')->assertSee('December 2026');

        $this->get(route('sales-orders.show', $sales))->assertOk()->assertSee('Being made')->assertSee($order->reference());
        Volt::test('work-orders.show', ['workOrder' => $order])->assertSee($sales->number())->assertSee('Overdue since 09 Dec')
            ->call('editSchedule')->assertSet('plannedStart', '2026-12-08')->set('dueOn', '2026-12-24')->set('priority', 'low')->call('saveSchedule')->assertHasNoErrors()
            ->assertSee('Low priority')->assertDontSee('Overdue');

        // Someone on the floor without Sales sees the order's number, not the customer.
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Floor', 'permissions' => ['production']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]));
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee($sales->number())->assertDontSee('Hamza')->assertDontSee(route('sales-orders.show', $sales));
        $this->get(route('work-orders.index'))->assertOk()->assertDontSee('Hamza');
    }
}
