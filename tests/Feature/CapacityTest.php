<?php

namespace Tests\Feature;

use App\Actions\CapacityLoad;
use App\Actions\Recipes;
use App\Actions\Routings;
use App\Actions\WorkCentres;
use App\Actions\WorkOrders;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\RecipeOwner;
use App\Enums\ServiceTradeTool;
use App\Models\Employee;
use App\Models\Plan;
use App\Models\RoutingStep;
use App\Models\StaffPunch;
use App\Models\WorkCentre;
use App\Models\WorkOrder;
use App\Support\CapacityCalendar;
use App\Support\CompanyPlanRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Work centres, routings, the load board and the earliest dates an order
 * fits, and the tool kept to its plan row, to manufacturers, and to shops
 * that plan production.
 *
 * Today is Thursday 10 Dec 2026. CNC-1 runs 8 hours, Monday to Saturday,
 * and needs 2 people but usually has 1, so it works 4 hours a day. The
 * paint line runs 8 hours with its 1 person. A steel almirah is cut on
 * CNC-1 (1 hour setup, 30 minutes a unit) then painted (12 minutes a unit).
 */
class CapacityTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private WorkCentre $cnc;

    private WorkCentre $paintLine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 1]]);
        $week = [1, 2, 3, 4, 5, 6];
        $this->cnc = WorkCentres::save($this->shop->id, null, ['code' => 'cnc-1', 'name' => 'CNC cutter', 'hoursPerDay' => 8, 'workingDays' => $week, 'crew' => 2, 'headcount' => 1]);
        $this->paintLine = WorkCentres::save($this->shop->id, null, ['code' => 'PAINT', 'name' => 'Paint line', 'hoursPerDay' => 8, 'workingDays' => $week, 'crew' => 1]);
        Routings::save($this->almirah, [
            ['name' => 'Cutting', 'workCentreId' => $this->cnc->id, 'setup' => 60, 'perUnit' => 30],
            ['name' => 'Painting', 'workCentreId' => $this->paintLine->id, 'setup' => '', 'perUnit' => 12],
        ]);
    }

    private function order(int $units, ?string $start, ?string $finish): WorkOrder
    {
        return WorkOrders::create($this->shop->id, $this->almirah->id, $units, null, null, null, $this->owner->id, ['planned_start' => $start, 'planned_finish' => $finish]);
    }

    private function refusal(callable $act): array
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('Expected a refusal.');
    }

    public function test_a_centres_day_follows_its_hours_days_people_and_shut_days(): void
    {
        WorkCentres::close($this->shop->id, null, '2026-12-25', 'Quaid Day');
        WorkCentres::close($this->shop->id, $this->cnc, '2026-12-14', 'Blade change');

        $days = CapacityCalendar::days($this->shop, collect([$this->cnc->load('staff'), $this->paintLine->load('staff')]), '2026-12-10', '2026-12-25');

        $this->assertSame(['minutes' => 240.0, 'people' => 1, 'closed' => null], $days[$this->cnc->id]['2026-12-10'], 'Half its crew, half its hours');
        $this->assertSame(480.0, $days[$this->paintLine->id]['2026-12-10']['minutes']);
        $this->assertSame('Not a working day', $days[$this->cnc->id]['2026-12-13']['closed'], 'Sunday');
        $this->assertSame(['Blade change', 480.0], [$days[$this->cnc->id]['2026-12-14']['closed'], $days[$this->paintLine->id]['2026-12-14']['minutes']]);
        $this->assertSame(['Quaid Day', 'Quaid Day'], [$days[$this->cnc->id]['2026-12-25']['closed'], $days[$this->paintLine->id]['2026-12-25']['closed']]);
        $this->assertSame(['closedOn'], array_keys($this->refusal(fn () => WorkCentres::close($this->shop->id, null, '2026-12-09', null))), 'Not a day gone');
    }

    public function test_with_attendance_the_people_on_a_centre_come_from_who_punched_in(): void
    {
        $ali = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ali', 'rate' => 40000, 'joined_on' => '2026-01-01']);
        $umar = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Umar', 'rate' => 40000, 'joined_on' => '2026-01-01']);
        WorkCentres::assignStaff($this->cnc, [$ali->id, $umar->id]);
        StaffPunch::create(['shop_id' => $this->shop->id, 'employee_id' => $ali->id, 'punched_at' => '2026-12-09 04:00:00', 'source' => 'desk']);
        StaffPunch::create(['shop_id' => $this->shop->id, 'employee_id' => $ali->id, 'punched_at' => '2026-12-10 04:00:00', 'source' => 'desk']);
        StaffPunch::create(['shop_id' => $this->shop->id, 'employee_id' => $umar->id, 'punched_at' => '2026-12-10 04:05:00', 'source' => 'desk']);

        $this->assertTrue($this->shop->usesTool(ServiceTradeTool::StaffAttendance));

        $days = CapacityCalendar::days($this->shop, collect([$this->cnc->fresh('staff')]), '2026-12-08', '2026-12-11')[$this->cnc->id];

        $this->assertSame([0, 1, 2, 2], array_column($days, 'people'), 'Nobody on Tuesday, Ali on Wednesday, both today, everyone named ahead');
        $this->assertSame([0.0, 240.0, 480.0, 480.0], array_column($days, 'minutes'));
    }

    public function test_the_register_and_routings_refuse_what_cannot_be_planned(): void
    {
        $this->assertSame('CNC-1', $this->cnc->code);
        $this->assertSame(['code'], array_keys($this->refusal(fn () => WorkCentres::save($this->shop->id, null, ['code' => 'CNC-1', 'name' => 'Another', 'hoursPerDay' => 8, 'workingDays' => [1], 'crew' => 1]))));
        $this->assertSame(['hoursPerDay'], array_keys($this->refusal(fn () => WorkCentres::save($this->shop->id, null, ['code' => 'X', 'name' => 'X', 'hoursPerDay' => 25, 'workingDays' => [1], 'crew' => 1]))));
        $this->assertSame(['workingDays'], array_keys($this->refusal(fn () => WorkCentres::save($this->shop->id, null, ['code' => 'X', 'name' => 'X', 'hoursPerDay' => 8, 'workingDays' => [], 'crew' => 1]))));
        $this->assertSame(['archive'], array_keys($this->refusal(fn () => WorkCentres::archive($this->cnc))), 'A routing uses it');

        $this->assertSame(['steps.0.workCentreId'], array_keys($this->refusal(fn () => Routings::save($this->steel, [['name' => 'Slit', 'workCentreId' => 999, 'perUnit' => 1]]))));
        $this->assertSame(['steps.0.perUnit'], array_keys($this->refusal(fn () => Routings::save($this->steel, [['name' => 'Slit', 'workCentreId' => $this->cnc->id]]))));
        $this->assertSame(360.0, Routings::steps($this->almirah)->first()->minutesFor(10), '1 hour setup and 30 minutes for each of 10');

        Routings::save($this->almirah, []);
        WorkCentres::archive($this->paintLine);
        $this->assertSame(0, RoutingStep::count());
        $this->assertNotNull($this->paintLine->fresh()->archived_at);
    }

    public function test_the_board_spreads_each_order_over_its_dates_and_marks_overloads(): void
    {
        $first = $this->order(10, '2026-12-10', '2026-12-11');
        $board = CapacityLoad::board($this->shop, '2026-12-10', 7);

        $this->assertSame([180.0, 180.0, 0.0], [$board['days'][$this->cnc->id]['2026-12-10']['load'], $board['days'][$this->cnc->id]['2026-12-11']['load'], $board['days'][$this->cnc->id]['2026-12-12']['load']]);
        $this->assertSame(60.0, $board['days'][$this->paintLine->id]['2026-12-10']['load']);

        $this->order(10, '2026-12-10', '2026-12-11');
        $this->order(4, null, null);
        $board = CapacityLoad::board($this->shop, '2026-12-10', 7);
        $this->assertSame(360.0, $board['days'][$this->cnc->id]['2026-12-10']['load'], 'More than its 240 minutes');
        $this->assertCount(1, $board['unscheduled']);
        $this->assertSame(228.0, $board['unscheduled'][0]['minutes'], '60 + 4 × 30 cutting, 4 × 12 painting');

        WorkOrders::issue($first, 4, '2026-12-10', $this->owner->id);
        WorkOrders::complete($first->fresh(), 4, 0, [], '2026-12-10', null, false, 0, null, $this->owner->id);
        $this->assertEquals(6, CapacityLoad::remaining($first->fresh('runs')));
        $board = CapacityLoad::board($this->shop, '2026-12-10', 7);
        $this->assertSame(300.0, $board['days'][$this->cnc->id]['2026-12-10']['load'], 'Only what is still to make: 180 + 120');

        $this->get(route('capacity.index'))->assertOk()->assertSee('data-overloaded', false)->assertSee('data-unscheduled', false)->assertSee('CNC-1');
    }

    public function test_the_earliest_dates_fit_around_the_other_orders(): void
    {
        $this->order(10, '2026-12-10', '2026-12-11');
        $next = $this->order(10, null, null);

        $this->assertSame(['start' => '2026-12-10', 'finish' => '2026-12-12'], CapacityLoad::earliest($this->shop, $next), 'An hour free on each of the first two days, the rest on Saturday');

        WorkCentres::close($this->shop->id, $this->cnc, '2026-12-12', null);
        $this->assertSame(['start' => '2026-12-10', 'finish' => '2026-12-14'], CapacityLoad::earliest($this->shop->fresh(), $next->fresh()), 'Past the Saturday it is shut and the Sunday');

        $this->assertNull(CapacityLoad::earliest($this->shop, $this->order(5000, null, null)), 'Not within a year');

        $this->get(route('work-orders.show', $next))->assertOk()->assertSee('data-order-capacity', false)->assertSee('Cutting 6 h at CNC-1');
        Volt::test('work-orders.show', ['workOrder' => $next->fresh()])->call('suggestDates')
            ->assertSet('plannedStart', '2026-12-10')->assertSet('plannedFinish', '2026-12-14')->assertDispatched('open-modal', name: 'work-order-schedule');
        $this->assertNull($next->fresh()->planned_start, 'Nothing is saved until someone saves the schedule');
    }

    public function test_the_screens(): void
    {
        $this->get(route('dashboard'))->assertSee(route('capacity.index'), false);
        $this->get(route('work-centres.index'))->assertOk()->assertSee('CNC cutter')->assertSee('1 usually on it');
        $this->get(route('capacity.routings'))->assertOk()->assertSee('Steel almirah');

        Volt::test('work-centres.index')->call('openForm')->set('code', 'weld')->set('name', 'Welding bay')->set('hoursPerDay', '7.5')
            ->set('workingDays', ['1', '2', '3'])->set('crew', '1')->call('save')->assertHasNoErrors();
        $this->assertSame([1, 2, 3], WorkCentre::where('code', 'WELD')->sole()->working_days);
        Volt::test('work-centres.index')->set('closeCentreId', '')->set('closedOn', '2026-12-25')->set('closeReason', 'Quaid Day')->call('close')->assertHasNoErrors();
        $this->assertSame(1, DB::table('work_centre_closures')->whereNull('work_centre_id')->count());

        Volt::test('capacity.routings')->call('edit', $this->almirah->id)->assertSet('rows.1.perUnit', '12')
            ->set('rows.1.perUnit', '15')->call('save')->assertHasNoErrors();
        $this->assertEquals(15, Routings::steps($this->almirah)->last()->minutes_per_unit);
    }

    public function test_it_is_only_for_plans_that_include_it_and_for_factories_that_plan_production(): void
    {
        $order = $this->order(2, null, null);
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'Factory', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:capacity' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);
        $this->actingAs($this->owner->fresh());

        $this->get(route('capacity.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('capacity.index'), false);
        $this->get(route('work-orders.show', $order))->assertOk()->assertDontSee('data-order-capacity', false);

        $plan->update(['feature_flags' => ['tool:capacity' => true, 'tool:production_planning' => false]]);
        $this->actingAs($this->owner->fresh());
        $this->assertFalse(CapacityLoad::enabled($this->shop->fresh()));
        $this->get(route('capacity.routings'))->assertNotFound();
        $this->get(route('work-centres.index'))->assertOk();

        $this->openCompany('trading_company');
        $this->assertFalse($this->shop->usesTool(CompanyTool::Capacity));
        $this->assertContains(CompanyTool::Capacity, CompanyPlanRows::TICKED_BY_HAND);
    }

    public function test_the_migration_unticks_it_on_the_company_plans_there_were(): void
    {
        $row = fn (string $group, array $flags) => DB::table('plans')->insertGetId(['business_group' => $group, 'name' => $group.uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => json_encode($flags), 'trial_days' => 0, 'is_active' => 1]);
        $old = $row('company', ['tool:quality' => true]);
        $food = $row('food', ['tool:tables' => true]);

        CompanyPlanRows::untick('tool:capacity');

        $flags = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true);
        $this->assertEquals(['tool:quality' => true, 'tool:capacity' => false], $flags($old));
        $this->assertSame(['tool:tables' => true], $flags($food));
    }
}
