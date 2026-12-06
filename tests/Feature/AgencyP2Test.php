<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\ForeignPayments;
use App\Actions\Projects;
use App\Actions\Retainers;
use App\Actions\StartLedger;
use App\Actions\Timesheets;
use App\Actions\UpdateSale;
use App\Enums\SalaryType;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\Project;
use App\Models\Sale;
use App\ReportQueries\LedgerHealthReport;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\Role;
use App\Models\Timesheet;
use App\Models\User;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency (Company group P2): staff log hours against a project and its
 * milestones at their hour cost; expenses are tagged to it; its profit is
 * what its milestones billed less that time and those expenses. A project
 * or retainer can be billed in US dollars, booked in rupees at the day's
 * rate, and a client's dollar payment keeps the rupee difference as an
 * exchange gain or loss, the same way a foreign purchase order does.
 */
class AgencyP2Test extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Employee $ayesha;

    protected Employee $bilal;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        // Rs 208,000 a month: Rs 1,000 an hour. Rs 4,000 a day: Rs 500 an hour.
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'designation' => 'Developer', 'rate' => 208000, 'joined_on' => '2026-01-01', 'user_id' => $this->owner->id]);
        $this->bilal = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'designation' => 'Designer', 'salary_type' => SalaryType::Daily, 'rate' => 4000, 'joined_on' => '2026-01-01']);
        $this->project = Projects::create($this->shop->id, $this->client->id, 'Online store', '2026-12-01', null, null, [
            ['title' => 'Design', 'amount' => 100000], ['title' => 'Build', 'amount' => 200000],
        ], $this->owner->id);
    }

    public function test_an_hour_costs_the_salary_worked_out_unless_set_and_logged_hours_keep_their_cost(): void
    {
        $this->assertSame([1000.0, 500.0], [Timesheets::hourCost($this->ayesha), Timesheets::hourCost($this->bilal)]);

        $design = $this->project->milestones[0];
        $entry = Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, $design->id, '2026-12-09', 6, 'Wireframes', $this->owner->id);
        $this->assertSame([1000.0, 6000.0], [(float) $entry->hourly_cost, $entry->cost()]);

        Timesheets::setHourCost($this->ayesha, 1500);
        $this->assertSame(1500.0, Timesheets::hourCost($this->ayesha->fresh()));
        $this->assertSame(6000.0, $entry->fresh()->cost(), 'A raise does not reprice old hours.');
        Timesheets::setHourCost($this->ayesha, '');
        $this->assertSame(1000.0, Timesheets::hourCost($this->ayesha->fresh()));
    }

    public function test_hours_are_checked(): void
    {
        $other = Projects::create($this->shop->id, $this->client->id, 'Other', null, null, null, [['title' => 'All', 'amount' => 1000]], $this->owner->id);
        Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-09', 20, null, $this->owner->id);

        foreach ([
            fn () => Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-09', 5, null, $this->owner->id),  // 25 in a day
            fn () => Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-11', 1, null, $this->owner->id),  // tomorrow
            fn () => Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-08', 0, null, $this->owner->id),
            fn () => Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, $other->milestones[0]->id, '2026-12-08', 1, null, $this->owner->id),
        ] as $i => $call) {
            try {
                $call();
                $this->fail("Case $i should be refused.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        Projects::complete($this->project);
        $this->expectException(ValidationException::class);
        Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-08', 1, null, $this->owner->id);
    }

    public function test_a_projects_profit_is_what_it_billed_less_time_and_tagged_expenses(): void
    {
        Projects::billMilestone($this->project->milestones[0], $this->owner->id);
        Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, null, '2026-12-08', 8, null, $this->owner->id);
        Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-09', 8, null, $this->owner->id);
        Expense::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'description' => 'Stock photos', 'amount' => 3000, 'expense_date' => '2026-12-09', 'payment_method' => 'cash', 'project_id' => $this->project->id]);
        Expense::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'description' => 'Rent', 'amount' => 50000, 'expense_date' => '2026-12-09', 'payment_method' => 'cash']);

        $profit = Projects::profit($this->project);

        // Billed Rs 100,000 (before any sales tax); time 8 x 1,000 + 8 x 500; Rs 3,000 tagged.
        $this->assertSame([100000.0, 16.0, 12000.0, 3000.0, 85000.0, 85.0], [$profit['billed'], $profit['hours'], $profit['labour'], $profit['expenses'], $profit['profit'], $profit['margin']]);
        $this->assertSame(['Ayesha', 'Bilal'], array_column($profit['byEmployee'], 'name'));
    }

    public function test_a_dollar_project_bills_at_the_days_rate_without_sales_tax_and_a_dollar_payment_keeps_the_difference(): void
    {
        $this->shop->forceFill(['sales_tax_enabled' => true, 'sales_tax_rate' => 16])->save();
        $project = Projects::create($this->shop->id, $this->client->id, 'App for a US client', null, null, null, [['title' => 'Phase 1', 'amount' => 1000]], $this->owner->id, 'USD', '280');

        $sale = Projects::billMilestone($project->milestones[0], $this->owner->id, '282');
        $this->assertSame([282000.0, 0.0, 'USD', 282.0, 1000.0], [(float) $sale->total, (float) $sale->tax_amount, $sale->currency->value, (float) $sale->exchange_rate, (float) $sale->foreign_total]);
        $this->assertSame(1000.0, Projects::figures($project)['due'], 'In dollars, like its milestones.');

        // $400 at 285: Rs 112,800 booked, Rs 114,000 in, a Rs 1,200 gain.
        $gain = ForeignPayments::receive($sale, 400, 285, 'cash', null, $this->owner->id);
        $this->assertSame([1200.0, 169200.0, 600.0], [$gain->gain(), $sale->fresh()->amountDue(), ForeignPayments::foreignDue($sale->fresh())]);

        // The rest at 279: it clears exactly.
        ForeignPayments::receive($sale->fresh(), 600, 279, 'cash', null, $this->owner->id);
        $this->assertSame(0.0, $sale->fresh()->amountDue());
        $this->assertSame(-600.0, ForeignPayments::gainOnSale($sale), 'Rs 1,200 gained, then Rs 1,800 lost: 600 x (279 - 282).');

        $cash = (new MoneyFlow($this->shop->id))->movements('2026-12-10', '2026-12-10')->whereIn('source', ['sale', 'fx']);
        $this->assertSame(114000.0 + 167400.0, round((float) $cash->sum('amount'), 2), 'What really came in.');
        $this->assertSame(-600.0, Projects::profit($project)['exchange']);

        $this->expectException(ValidationException::class);
        ForeignPayments::receive($sale->fresh(), 1, 280, 'cash', null, $this->owner->id);
    }

    public function test_a_foreign_bill_is_not_edited_and_cancelling_it_lets_the_milestone_bill_again(): void
    {
        $project = Projects::create($this->shop->id, $this->client->id, 'US app', null, null, null, [['title' => 'Phase 1', 'amount' => 500]], $this->owner->id, 'USD', '280');
        $sale = Projects::billMilestone($project->milestones[0], $this->owner->id);
        $this->assertSame(140000.0, (float) $sale->total, 'The project rate when none is given.');

        try {
            UpdateSale::handle($sale, [], 0, $this->client->id, $this->owner->id, '2026-12-10');
            $this->fail('Should refuse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('USD', collect($e->errors())->flatten()->implode(' '));
        }

        CancelSale::handle($sale, $this->owner->id, 'wrong rate');
        $this->assertSame(141000.0, (float) Projects::billMilestone($project->milestones[0]->fresh(), $this->owner->id, '282')->total);
    }

    public function test_a_dollar_retainer_bills_each_month_at_its_rate(): void
    {
        $retainer = Retainers::save(null, $this->shop->id, $this->client->id, 'Support', 300, 5, '2026-12-01', null, $this->owner->id, 'USD', '281.5');
        $sale = Retainers::billNow($retainer, $this->owner->id);

        $this->assertSame([84450.0, 'USD', 300.0], [(float) $sale->total, $sale->currency->value, (float) $sale->foreign_total]);
    }

    public function test_the_screens_log_hours_tag_expenses_show_profit_and_bill_and_take_dollars(): void
    {
        Volt::test('timesheets.index')
            ->assertSet('employeeId', (string) $this->ayesha->id)
            ->set('projectId', (string) $this->project->id)->set('milestoneId', (string) $this->project->milestones[0]->id)
            ->set('hours', '4')->call('log')->assertHasNoErrors()
            ->set('hourCosts.'.$this->bilal->id, '700')->call('saveHourCost', $this->bilal->id)->assertHasNoErrors()
            ->assertSee('Rs 4,000.00');
        $this->assertSame(700.0, Timesheets::hourCost($this->bilal->fresh()));

        Volt::test('expenses.index')->assertSee('data-expense-project', false)
            ->set('description', 'Hosting')->set('amount', '2500')->set('projectId', (string) $this->project->id)->call('save')->assertHasNoErrors();
        $this->assertSame($this->project->id, Expense::latest('id')->first()->project_id);

        Volt::test('projects.show', ['project' => $this->project])->assertSee('data-project-profit', false)->assertSee('Rs -6,500.00')->assertSee('Ayesha');

        Volt::test('projects.index')->call('openForm')->set('customerId', (string) $this->client->id)->set('name', 'US app')->set('currency', 'USD')->set('exchangeRate', '280')
            ->set('milestones.0.title', 'Phase 1')->set('milestones.0.amount', '1000')->call('save')->assertHasNoErrors();
        $usd = Project::latest('id')->first();
        Volt::test('projects.show', ['project' => $usd])->assertSee('USD 1,000.00')->set('billRate', '283')->call('bill', $usd->milestones[0]->id);
        $sale = Sale::latest('id')->first();
        $this->assertSame([283000.0, 'USD'], [(float) $sale->total, $sale->currency->value]);

        Volt::test('sales.show', ['sale' => $sale])->assertSee('data-foreign-payment-form', false)->assertSee('USD 1,000.00')
            ->set('foreignAmount', '1000')->set('paymentRate', '284')->call('receiveForeign')->assertHasNoErrors();
        $this->assertSame([0.0, 1000.0], [$sale->fresh()->amountDue(), ForeignPayments::gainOnSale($sale)]);

        $this->get(route('reports.project-profit', ['show' => 'all']))->assertOk()->assertSee('data-project-profit-report', false)->assertSee('US app');
        $this->get(route('reports.index'))->assertSee('Project profit');
    }

    public function test_timesheets_are_for_agencies_and_staff_see_only_their_own(): void
    {
        Timesheets::log($this->shop->id, $this->bilal->id, $this->project->id, null, '2026-12-09', 3, 'Logo', $this->owner->id);
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Developer', 'permissions' => ['sales']]);
        $staff = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->ayesha->update(['user_id' => $staff->id]);
        $this->actingAs($staff);

        Volt::test('timesheets.index')->assertDontSee('Logo')->assertDontSee('data-hour-costs', false)
            ->set('projectId', (string) $this->project->id)->set('employeeId', (string) $this->bilal->id)->set('hours', '2')->call('log')->assertHasNoErrors();
        $this->assertSame($this->ayesha->id, Timesheet::latest('id')->first()->employee_id, 'Logged as themselves, whatever was sent.');

        $this->actingAs($this->owner);
        $this->openCompany('manufacturer');
        $this->get(route('timesheets.index'))->assertNotFound();
    }

    public function test_the_ledger_holds_the_exchange_gain_and_stays_healthy(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }

        $project = Projects::create($this->shop->id, $this->client->id, 'US app', null, null, null, [['title' => 'Phase 1', 'amount' => 1000]], $this->owner->id, 'USD', '280');
        $sale = Projects::billMilestone($project->milestones[0], $this->owner->id, '282');
        ForeignPayments::receive($sale, 1000, 285, 'cash', null, $this->owner->id);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);

        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));
        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));

        $fx = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::EXCHANGE_DIFFERENCE)->value('id');
        $this->assertSame(-3000.0, round(DB::table('ledger_lines')->where('ledger_account_id', $fx)->sum('amount_paise') / 100, 2), 'A Rs 3,000 gain is a credit.');
    }
}
