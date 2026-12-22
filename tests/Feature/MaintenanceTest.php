<?php

namespace Tests\Feature;

use App\Actions\CancelExpense;
use App\Actions\CreateStockIn;
use App\Actions\MaintenanceJobs;
use App\Actions\MaintenancePlans;
use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\Routings;
use App\Actions\StartLedger;
use App\Actions\UpdateExpense;
use App\Actions\WorkCentres;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceKind;
use App\Enums\RecipeOwner;
use App\Enums\StockMovementKind;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Mail\MaintenanceDueMail;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\LedgerOutbox;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePlan;
use App\Models\Plan;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\WorkCentre;
use App\ReportQueries\LedgerHealthReport;
use App\Support\CapacityCalendar;
use App\Support\CompanyPlanRows;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Preventive schedules by days and units made, reminders, breakdowns that
 * take a machine off the capacity board, spare parts out of stock as a
 * Repairs & Maintenance expense with no cash paid, the screens, and the tool
 * kept to its plan row and to manufacturers.
 *
 * Today is Thursday 10 Dec 2026. CNC-1 cuts steel almirahs (1 kg of steel
 * each). The store holds 5 cutter blades bought at Rs 2,000 each.
 */
class MaintenanceTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private WorkCentre $cnc;

    private WorkCentre $paintLine;

    private Product $blade;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 1]]);
        $week = [1, 2, 3, 4, 5, 6];
        $this->cnc = WorkCentres::save($this->shop->id, null, ['code' => 'CNC-1', 'name' => 'CNC cutter', 'hoursPerDay' => 8, 'workingDays' => $week, 'crew' => 1]);
        $this->paintLine = WorkCentres::save($this->shop->id, null, ['code' => 'PAINT', 'name' => 'Paint line', 'hoursPerDay' => 8, 'workingDays' => $week, 'crew' => 1]);
        Routings::save($this->almirah, [['name' => 'Cutting', 'workCentreId' => $this->cnc->id, 'perUnit' => 30]]);
        $this->blade = $this->material('Cutter blade', 'piece', 2000, 'Spares');
        CreateStockIn::handle([['product_id' => $this->blade->id, 'quantity' => 5, 'cost_price' => 2000, 'selling_price' => 0]], $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
    }

    private function plan(WorkCentre $centre, string $name, ?int $days, ?int $units, string $lastDone): MaintenancePlan
    {
        return MaintenancePlans::save($this->shop->id, null, ['workCentreId' => $centre->id, 'name' => $name, 'everyDays' => $days, 'everyUnits' => $units, 'lastDoneOn' => $lastDone]);
    }

    private function breakdown(?string $downFrom = '2026-12-10'): MaintenanceJob
    {
        return MaintenanceJobs::open($this->shop->id, ['workCentreId' => $this->cnc->id, 'kind' => MaintenanceKind::Breakdown->value, 'problem' => 'Spindle jammed', 'reportedOn' => '2026-12-10', 'downFrom' => $downFrom], $this->owner->id);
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

    private function balance(string $code): float
    {
        return LedgerLine::whereIn('ledger_account_id', LedgerAccount::where('shop_id', $this->shop->id)->where('code', $code)->pluck('id'))->sum('amount_paise') / 100;
    }

    public function test_a_schedule_is_due_by_its_days_or_the_units_made_through_its_machine(): void
    {
        $late = $this->plan($this->paintLine, 'Clean spray guns', 30, null, '2026-11-05');
        $byUnits = $this->plan($this->cnc, 'Change blade', null, 50, '2026-12-01');
        $fine = $this->plan($this->cnc, 'Oil change', 90, null, '2026-12-01');
        ProductionRuns::record($this->shop->id, $this->almirah->id, 10, '2026-11-30', null, null, $this->owner->id);
        ProductionRuns::record($this->shop->id, $this->almirah->id, 46, '2026-12-05', null, null, $this->owner->id);

        $due = MaintenancePlans::due($this->shop)->keyBy(fn (array $row) => $row['plan']->id);

        $this->assertSame([$late->id, $byUnits->id, $fine->id], $due->keys()->all(), 'Most urgent first');
        $this->assertSame(['overdue', '2026-12-05', -5], [$due[$late->id]['state'], $due[$late->id]['nextOn'], $due[$late->id]['daysLeft']]);
        $this->assertSame(['soon', 46.0, 4.0], [$due[$byUnits->id]['state'], $due[$byUnits->id]['unitsSince'], $due[$byUnits->id]['unitsLeft']], 'The run before it was last done is not counted');
        $this->assertSame('ok', $due[$fine->id]['state']);

        $this->assertSame(['everyUnits'], array_keys($this->refusal(fn () => $this->plan($this->paintLine, 'Filters', null, 100, '2026-12-01'))), 'No routing goes through the paint line');
        $this->assertSame(['everyDays'], array_keys($this->refusal(fn () => $this->plan($this->cnc, 'Filters', null, null, '2026-12-01'))));
        $this->assertSame(['archive'], array_keys($this->refusal(fn () => WorkCentres::archive($this->paintLine))), 'It has a schedule');
    }

    public function test_the_owner_is_told_once_and_doing_it_starts_the_count_again(): void
    {
        Mail::fake();
        $late = $this->plan($this->paintLine, 'Clean spray guns', 30, null, '2026-11-05');
        $this->plan($this->cnc, 'Check belts', 14, null, '2026-11-29');
        $this->plan($this->cnc, 'Oil change', 90, null, '2026-12-01');

        $this->assertSame(2, MaintenancePlans::remind());
        Mail::assertQueued(MaintenanceDueMail::class, fn (MaintenanceDueMail $mail) => $mail->hasTo($this->owner->email)
            && array_column($mail->tasks, 'when') === ['Due now', 'In 3 days'] && $mail->tasks[0]['machine'] === 'PAINT · Paint line');
        $this->assertSame(0, MaintenancePlans::remind(), 'Told once');

        $job = MaintenanceJobs::open($this->shop->id, ['planId' => $late->id, 'reportedOn' => '2026-12-10'], $this->owner->id);
        $this->assertSame([MaintenanceKind::Planned, 'Clean spray guns'], [$job->kind, $job->problem]);
        MaintenanceJobs::complete($job, '2026-12-10', 'Guns stripped and cleaned', null, $this->owner->id);

        $this->assertSame(['2026-12-10', null], [$late->fresh()->last_done_on->toDateString(), $late->fresh()->reminded_at]);
        $this->assertSame('ok', MaintenancePlans::due($this->shop)->firstWhere('plan.id', $late->id)['state']);
        $this->assertSame(['doneOn'], array_keys($this->refusal(fn () => MaintenanceJobs::complete($this->breakdown(), '2026-12-11', null, null, null))), 'Not a day ahead');
    }

    public function test_a_machine_down_works_no_hours_on_the_capacity_board(): void
    {
        $job = $this->breakdown();
        $calendar = fn () => CapacityCalendar::days($this->shop, collect([$this->cnc->fresh('staff')]), '2026-12-09', '2026-12-12')[$this->cnc->id];

        $this->assertSame([null, 'Down: MJ-0001', null, null], array_column($calendar(), 'closed'), 'Open with no end: down until today');

        MaintenanceJobs::complete($job, '2026-12-10', 'New spindle bearing', '2026-12-11', $this->owner->id);
        $this->assertSame([480.0, 0.0, 0.0, 480.0], array_column($calendar(), 'minutes'), 'Back on Friday');

        $other = MaintenanceJobs::open($this->shop->id, ['workCentreId' => $this->cnc->id, 'problem' => 'Coolant leak', 'reportedOn' => '2026-12-10', 'downFrom' => '2026-12-12', 'downTo' => '2026-12-12'], null);
        $this->assertSame('Down: MJ-0002', $calendar()['2026-12-12']['closed']);
        MaintenanceJobs::cancel($other, 'Fixed itself', $this->owner->id);
        $this->assertNull($calendar()['2026-12-12']['closed']);
        $this->assertSame(['downTo'], array_keys($this->refusal(fn () => MaintenanceJobs::update($this->breakdown(), ['downFrom' => '2026-12-10', 'downTo' => '2026-12-09']))));
    }

    public function test_spare_parts_leave_stock_as_a_repairs_expense_with_no_cash_paid(): void
    {
        $this->shop = $this->shop->fresh()->ledger_started_at ? $this->shop->fresh() : StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
        $job = $this->breakdown();

        $part = MaintenanceJobs::usePart($job, $this->blade->id, 2, '2026-12-10', $this->owner->id);

        $this->assertEquals([3, 4000, 4000], [$this->blade->fresh()->stock_quantity, $part->cost, $job->fresh()->parts_cost]);
        $expense = Expense::where('maintenance_job_id', $job->id)->sole();
        $this->assertEquals(4000, $expense->amount);
        $this->assertSame(StockMovementKind::MaintenanceUse, StockMovement::where('product_id', $this->blade->id)->latest('id')->first()->kind);
        $this->assertCount(0, (new MoneyFlow($this->shop->id))->movements()->where('source', 'expense'), 'No cash left for it');
        $this->assertSame(['editAmount'], array_keys($this->refusal(fn () => UpdateExpense::handle($expense, 'x', 1, '2026-12-10', $this->owner->id))));
        $this->assertSame(['cancelReason'], array_keys($this->refusal(fn () => CancelExpense::handle($expense, $this->owner->id, 'x'))));
        $this->assertSame(['partQuantity'], array_keys($this->refusal(fn () => MaintenanceJobs::usePart($job, $this->blade->id, 4, '2026-12-10', null))), 'Only 3 left');

        $this->assertLedger(4000);

        MaintenanceJobs::undoPart($part, $this->owner->id);
        $this->assertEquals([5, 0], [$this->blade->fresh()->stock_quantity, $job->fresh()->parts_cost]);
        $this->assertTrue($expense->fresh()->isCancelled());
        $this->assertLedger(0);

        MaintenanceJobs::usePart($job->fresh(), $this->blade->id, 1, '2026-12-10', null);
        MaintenanceJobs::cancel($job->fresh(), null, $this->owner->id);
        $this->assertEquals(5, $this->blade->fresh()->stock_quantity);
        $this->assertSame(MaintenanceJobStatus::Cancelled, $job->fresh()->status);
        $this->assertSame(0, Expense::where('maintenance_job_id', $job->id)->where('status', '!=', 'cancelled')->count());
        $this->assertLedger(0);
    }

    private function assertLedger(float $repairs): void
    {
        app(LedgerPoster::class)->drain(limit: 100000);
        $this->assertNull(LedgerOutbox::whereNotNull('last_error')->value('last_error'));
        $this->assertEquals($repairs, $this->balance(Chart::REPAIRS_MAINTENANCE));
        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'));

        foreach ((new LedgerHealthReport($this->shop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'] ?? 0.0, abs($check['unexplained']), json_encode($check));
        }
    }

    public function test_the_screens(): void
    {
        $plan = $this->plan($this->cnc, 'Oil change', 30, null, '2026-11-01');
        $job = $this->breakdown();
        MaintenanceJobs::usePart($job, $this->blade->id, 1, '2026-12-10', $this->owner->id);

        $this->get(route('dashboard'))->assertSee(route('maintenance.index'), false);
        $this->get(route('maintenance.index'))->assertOk()->assertSee('Oil change')->assertSee('data-state="overdue"', false);
        $this->get(route('maintenance.jobs'))->assertOk()->assertSee('MJ-0001')->assertSee('Spindle jammed');
        $this->get(route('maintenance.job', $job))->assertOk()->assertSee('Cutter blade')->assertSee('data-use-part', false);
        $this->get(route('expenses.index'))->assertOk()->assertSee('From Maintenance');
        $this->get(route('work-centres.index'))->assertOk()->assertSee('CNC cutter');

        Volt::test('maintenance.index')->call('openForm')->set('workCentreId', (string) $this->paintLine->id)->set('name', 'Filters')
            ->set('everyDays', '60')->set('lastDoneOn', '2026-12-01')->call('save')->assertHasNoErrors();
        $this->assertSame(2, MaintenancePlan::count());
        Volt::test('maintenance.index')->call('start', $plan->id)->assertRedirect(route('maintenance.job', MaintenanceJob::latest('id')->first()));
        Volt::test('maintenance.index')->call('openBreakdown')->set('breakdownCentreId', (string) $this->paintLine->id)->set('problem', 'Fan dead')
            ->call('reportBreakdown')->assertHasNoErrors();
        $this->assertSame(3, MaintenanceJob::count());

        Volt::test('maintenance.job', ['job' => $job->fresh()])->set('partId', (string) $this->blade->id)->set('partQuantity', '1')->call('usePart')->assertHasNoErrors()
            ->set('workDone', 'Spindle replaced')->call('complete')->assertHasNoErrors();
        $this->assertEquals([3, MaintenanceJobStatus::Done, '2026-12-10'], [$this->blade->fresh()->stock_quantity, $job->fresh()->status, $job->fresh()->down_to->toDateString()]);
    }

    public function test_it_is_only_for_plans_that_include_it_and_only_for_factories(): void
    {
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'Factory', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:maintenance' => false, 'tool:capacity' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);
        $this->actingAs($this->owner->fresh());

        $this->get(route('maintenance.index'))->assertNotFound();
        $this->get(route('work-centres.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('maintenance.index'), false);
        $this->breakdown();
        $this->assertSame([], MaintenanceJobs::downtime($this->shop->fresh(), '2026-12-10', '2026-12-10'), 'Off: it no longer takes hours off');

        $plan->update(['feature_flags' => ['tool:maintenance' => true, 'tool:capacity' => false]]);
        $this->actingAs($this->owner->fresh());
        $this->get(route('work-centres.index'))->assertOk()->assertSee(route('maintenance.jobs'), false)->assertDontSee(route('capacity.routings'), false);

        $this->openCompany('trading_company');
        $this->assertFalse($this->shop->usesTool(CompanyTool::Maintenance));
        $this->assertContains(CompanyTool::Maintenance, CompanyPlanRows::TICKED_BY_HAND);
    }

    public function test_the_migration_unticks_it_on_the_company_plans_there_were(): void
    {
        $row = fn (string $group, array $flags) => DB::table('plans')->insertGetId(['business_group' => $group, 'name' => $group.uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => json_encode($flags), 'trial_days' => 0, 'is_active' => 1]);
        $old = $row('company', ['tool:capacity' => true]);
        $food = $row('food', ['tool:tables' => true]);

        CompanyPlanRows::untick('tool:maintenance');

        $flags = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true);
        $this->assertEquals(['tool:capacity' => true, 'tool:maintenance' => false], $flags($old));
        $this->assertSame(['tool:tables' => true], $flags($food));
    }
}
