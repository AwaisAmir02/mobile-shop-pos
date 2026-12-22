<?php

namespace Tests\Feature;

use App\Actions\ClientWithholding;
use App\Actions\CustomerPayments;
use App\Actions\ForeignPayments;
use App\Actions\Projects;
use App\Actions\SalesTaxSettings;
use App\Actions\Timesheets;
use App\Enums\ShopModule;
use App\Models\Employee;
use App\Models\Project;
use App\Models\Role;
use App\Models\Timesheet;
use App\Models\User;
use App\Support\ProjectScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency's projects, who sees what of them (agency round, A0): editing
 * milestones keeps the hours logged on them; staff cost and profit need
 * Payroll access; the Projects permission shows the work without the money;
 * a role can be limited to its own projects; what a client has paid on a
 * project is counted with its sales tax; and an agency lists its staff
 * without the payroll plan.
 */
class ProjectAccessTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Employee $ayesha;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'designation' => 'Developer', 'rate' => 208000, 'joined_on' => '2026-01-01']);
        $this->project = Projects::create($this->shop->id, $this->client->id, 'Online store', '2026-12-01', null, null, [
            ['title' => 'Design', 'amount' => 100000], ['title' => 'Build', 'amount' => 200000],
        ], $this->owner->id);
    }

    /** Signs in a new staff user with these screens, linked to Ayesha's staff record. */
    protected function staff(array $permissions, bool $ownOnly = false): User
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Role '.uniqid(), 'permissions' => $permissions, 'own_projects_only' => $ownOnly]);
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->ayesha->update(['user_id' => $user->id]);
        $this->actingAs($user);

        return $user;
    }

    public function test_editing_milestones_keeps_the_hours_logged_on_them(): void
    {
        [$design, $build] = $this->project->milestones->all();
        $entry = Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, $build->id, '2026-12-09', 6, null, $this->owner->id);

        Volt::test('projects.show', ['project' => $this->project])->call('editMilestones')
            ->set('unbilled.1.title', 'Build and test')->set('unbilled.1.amount', '250000')
            ->set('unbilled.2.title', 'Launch')->set('unbilled.2.amount', '50000')
            ->call('saveMilestones')->assertHasNoErrors();

        $this->assertSame($build->id, $entry->fresh()->project_milestone_id);
        $this->assertSame([[$design->id, 'Design', 100000.0], [$build->id, 'Build and test', 250000.0]], $this->project->milestones()->get()->take(2)->map(fn ($m) => [$m->id, $m->title, (float) $m->amount])->all());
        $this->assertSame('Launch', $this->project->milestones()->get()->last()->title);

        // A cleared row is removed; its hours stay on the project.
        Volt::test('projects.show', ['project' => $this->project])->call('editMilestones')
            ->set('unbilled.1.title', '')->set('unbilled.1.amount', '')->call('saveMilestones')->assertHasNoErrors();
        $this->assertSame(['Design', 'Launch'], $this->project->milestones()->get()->pluck('title')->all());
        $this->assertSame([$this->project->id, null], [$entry->fresh()->project_id, $entry->fresh()->project_milestone_id]);
    }

    public function test_a_milestone_billed_while_it_was_being_edited_is_not_changed_or_doubled(): void
    {
        $page = Volt::test('projects.show', ['project' => $this->project])->call('editMilestones')->set('unbilled.0.amount', '1');
        Projects::billMilestone($this->project->milestones[0], $this->owner->id);

        $page->call('saveMilestones')->assertHasErrors('milestone');
        $this->assertSame([100000.0, 200000.0], $this->project->milestones()->get()->map(fn ($m) => (float) $m->amount)->all());

        // Another project's milestone can't be reached through the form.
        $other = Projects::create($this->shop->id, $this->client->id, 'Other', null, null, null, [['title' => 'All', 'amount' => 1000]], $this->owner->id);
        $this->expectException(ValidationException::class);
        Projects::saveMilestones($this->project, [['id' => $other->milestones[0]->id, 'title' => 'Mine now', 'amount' => 5]]);
    }

    public function test_staff_cost_and_profit_need_payroll_access(): void
    {
        Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, null, '2026-12-09', 6, null, $this->owner->id);
        Projects::billMilestone($this->project->milestones[0], $this->owner->id);

        Volt::test('projects.show', ['project' => $this->project])->assertSee('data-staff-cost', false)->assertSee('6,000.00')->assertSee('94,000.00');

        $this->staff(['sales', 'reports']);
        Volt::test('projects.show', ['project' => $this->project])
            ->assertSee('100,000.00')->assertSee('Ayesha')->assertSee('data-project-hours', false)
            ->assertDontSee('data-staff-cost', false)->assertDontSee('6,000.00')->assertDontSee('94,000.00');
        Volt::test('timesheets.index')->assertSee('Online store')->assertDontSee('6,000.00')->assertDontSee('an hour');
        $this->get(route('reports.project-profit'))->assertForbidden();
        $this->get(route('reports.index'))->assertDontSee('Project profit');

        $this->staff(['sales', 'reports', 'payroll']);
        Volt::test('projects.show', ['project' => $this->project])->assertSee('data-staff-cost', false);
        $this->get(route('reports.project-profit'))->assertOk();
    }

    public function test_the_projects_permission_shows_the_work_and_no_money(): void
    {
        Projects::billMilestone($this->project->milestones[0], $this->owner->id);
        $this->staff(['projects']);

        $this->get(route('projects.index'))->assertOk()->assertSee('Online store')->assertDontSee('300,000')->assertDontSee('data-new-project', false)
            ->assertSee(route('timesheets.index'), false)->assertDontSee(route('quotations.index'), false);
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('Design')->assertSee('Build')
            ->assertDontSee('100,000')->assertDontSee('200,000')->assertDontSee('data-bill-milestone', false)->assertDontSee('data-project-profit', false)->assertDontSee('INV');
        $this->get(route('sales.index'))->assertForbidden();
        $this->get(route('retainers.index'))->assertForbidden();
        $this->get(route('quotations.index'))->assertForbidden();

        // Not by calling the actions either.
        foreach ([['bill', $this->project->milestones[1]->id], ['editMilestones'], ['saveMilestones'], ['complete'], ['cancelProject'], ['editTeam'], ['saveTeam']] as $call) {
            Volt::test('projects.show', ['project' => $this->project])->call(...$call)->assertForbidden();
        }
        Volt::test('projects.index')->call('openForm')->assertForbidden();
        Volt::test('projects.index')->call('save')->assertForbidden();
        $this->assertNull($this->project->milestones()->get()[1]->sale_id);

        // They log their own time.
        Volt::test('timesheets.index')->set('projectId', (string) $this->project->id)->set('hours', '3')->call('log')->assertHasNoErrors();
        $this->assertSame($this->ayesha->id, Timesheet::sole()->employee_id);

        $this->staff(['customers']);
        $this->get(route('projects.index'))->assertForbidden();
    }

    public function test_a_role_limited_to_its_own_projects_sees_only_those_it_is_on_the_team_of(): void
    {
        $mine = Projects::create($this->shop->id, $this->client->id, 'Brand film', null, null, null, [['title' => 'All', 'amount' => 1000]], $this->owner->id);
        $entry = Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, null, '2026-12-08', 1, 'Before', $this->owner->id);
        $user = $this->staff(['projects', 'expenses'], ownOnly: true);

        $this->assertSame([], ProjectScope::idsFor($user), 'On no team: none, never everything.');
        $this->get(route('projects.index'))->assertOk()->assertDontSee('Brand film')->assertDontSee('Online store');

        $this->actingAs($this->owner);
        Volt::test('projects.show', ['project' => $mine])->call('editTeam')->set('team', [(string) $this->ayesha->id])->call('saveTeam')->assertHasNoErrors()->assertSee('Ayesha');

        $this->actingAs($user);
        $this->get(route('projects.index'))->assertOk()->assertSee('Brand film')->assertDontSee('Online store');
        $this->get(route('projects.show', $mine))->assertOk();
        $this->get(route('projects.show', $this->project))->assertNotFound();
        Volt::test('expenses.index')->assertSee('Brand film')->assertDontSee('Online store');

        $page = Volt::test('timesheets.index')->assertSee('Brand film')->assertDontSee('Online store')->assertDontSee('Before');
        $page->set('hours', '2')->set('projectId', (string) $this->project->id)->call('log')->assertHasErrors('projectId');
        $page->set('projectId', (string) $mine->id)->call('log')->assertHasNoErrors();
        $this->assertSame([$entry->id, $mine->id], [Timesheet::oldest('id')->first()->id, Timesheet::latest('id')->first()->project_id]);

        // The owner is never limited, and neither is a role without the option.
        $this->assertNull(ProjectScope::idsFor($this->owner));
        $this->assertNull(ProjectScope::idsFor($this->staff(['projects'])));
    }

    public function test_a_limited_user_who_starts_a_project_is_on_its_team(): void
    {
        $user = $this->staff(['projects', 'sales'], ownOnly: true);
        $project = Projects::create($this->shop->id, $this->client->id, 'Mine', null, null, null, [['title' => 'All', 'amount' => 1000]], $user->id);

        $this->assertSame([$project->id], ProjectScope::idsFor($user));
        $this->assertSame(0, $this->project->members()->count(), 'An owner\'s project starts with no team.');

        $stranger = Employee::withoutGlobalScopes()->create(['shop_id' => \App\Models\Shop::create(['name' => 'Elsewhere'])->id, 'name' => 'Stranger', 'rate' => 1]);
        $this->expectException(ValidationException::class);
        Projects::setTeam($project, [$stranger->id]);
    }

    public function test_the_role_form_limits_a_role_to_its_own_projects_for_agencies_only(): void
    {
        Volt::test('settings.index')->set('tab', 'roles')->assertSee('data-own-projects', false)->assertSee('Projects: Work')
            ->set('roleName', 'Designer')->set('rolePermissions', ['projects'])->set('roleOwnProjectsOnly', true)->call('saveRole')->assertHasNoErrors();
        $role = Role::where('name', 'Designer')->sole();
        $this->assertTrue($role->own_projects_only);

        Volt::test('settings.index')->set('tab', 'roles')->call('openRoleEdit', $role->id)->assertSet('roleOwnProjectsOnly', true)->set('roleOwnProjectsOnly', false)->call('saveRole');
        $this->assertFalse($role->fresh()->own_projects_only);

        $includes = ShopModule::Sales->includesLabel($this->shop);
        $this->openCompany('manufacturer');
        $this->assertStringContainsString('Projects: Work', $includes);
        $this->assertStringNotContainsString('Projects: Work', ShopModule::Sales->includesLabel($this->shop));
        Volt::test('settings.index')->set('tab', 'roles')->assertDontSee('data-own-projects', false)->assertDontSee('Projects: Work')
            ->set('roleName', 'Clerk')->set('rolePermissions', ['sales'])->set('roleOwnProjectsOnly', true)->call('saveRole');
        $this->assertFalse(Role::where('name', 'Clerk')->sole()->own_projects_only);
    }

    public function test_received_counts_the_sales_tax_and_keeps_withheld_tax_apart(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 16], null, null);
        $sale = Projects::billMilestone($this->project->milestones[0], $this->owner->id);
        $this->assertSame(['invoiced' => 116000.0, 'tax' => 16000.0, 'received' => 0.0, 'withheld' => 0.0, 'credited' => 0.0, 'due' => 116000.0], Projects::collected($this->project));

        CustomerPayments::receiveAtCounter($this->client, 50000, 'cash', null, $this->owner->id);
        ClientWithholding::record($sale->fresh(), 10000, 'WHT-1', '2026-12-10', $this->owner->id);

        // Rs 100,000 billed less Rs 56,000 owed would have said Rs 44,000: Rs 50,000 came in, and Rs 10,000 was withheld.
        $this->assertSame(['invoiced' => 116000.0, 'tax' => 16000.0, 'received' => 50000.0, 'withheld' => 10000.0, 'credited' => 0.0, 'due' => 56000.0], Projects::collected($this->project));
        $this->assertSame(['value' => 300000.0, 'billed' => 100000.0, 'unbilled' => 200000.0, 'due' => 56000.0], Projects::figures($this->project));

        Volt::test('projects.show', ['project' => $this->project])->assertSee('Received')->assertSee('Rs 50,000.00')->assertSee('Rs 10,000.00 tax withheld')->assertSee('Rs 116,000.00 invoiced');
        Volt::test('projects.index')->assertSee('Received')->assertSee('Rs 50,000.00');
    }

    public function test_received_on_a_foreign_project_is_in_its_currency(): void
    {
        $project = Projects::create($this->shop->id, $this->client->id, 'US app', null, null, null, [['title' => 'Phase 1', 'amount' => 1000], ['title' => 'Phase 2', 'amount' => 500]], $this->owner->id, 'USD', '280');
        $sale = Projects::billMilestone($project->milestones[0], $this->owner->id, '282');
        ForeignPayments::receive($sale, 400, 285, 'cash', null, $this->owner->id);

        $this->assertSame(['invoiced' => 1000.0, 'tax' => 0.0, 'received' => 400.0, 'withheld' => 0.0, 'credited' => 0.0, 'due' => 600.0], Projects::collected($project));
        Volt::test('projects.index')->assertSee('USD 400.00');
    }

    public function test_an_agency_lists_its_staff_without_the_payroll_plan(): void
    {
        $this->assertFalse((bool) $this->shop->payroll_enabled);
        $login = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'name' => 'Zara Login']);

        $this->get(route('dashboard'))->assertSee(route('staff.index'), false);
        $this->get(route('staff.index'))->assertOk();
        Volt::test('staff.index')->assertSee('Ayesha')->assertDontSee('208,000')->assertDontSee('Takes bookings')->assertDontSee(route('staff-earnings.index'), false);
        Volt::test('staff.index')->call('open')->set('name', 'Zara')->set('designation', 'Designer')->set('userId', (string) $login->id)->call('save')->assertHasNoErrors();
        $zara = Employee::where('name', 'Zara')->sole();
        $this->assertSame([$login->id, 0.0], [$zara->user_id, (float) $zara->rate]);

        // One login, one person; and editing someone never touches their pay.
        Volt::test('staff.index')->call('open', $this->ayesha->id)->set('userId', (string) $login->id)->call('save')->assertHasErrors('userId');
        Volt::test('staff.index')->call('open', $this->ayesha->id)->set('phone', '03001234567')->call('save')->assertHasNoErrors();
        $this->assertSame(208000.0, (float) $this->ayesha->fresh()->rate);

        $this->get(route('staff-earnings.index'))->assertNotFound();
        $this->openCompany('manufacturer');
        $this->get(route('staff.index'))->assertNotFound();
    }
}
