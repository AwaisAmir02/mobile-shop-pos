<?php

namespace Tests\Feature;

use App\Actions\Projects;
use App\Actions\ProjectTasks;
use App\Actions\Timesheets;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\Role;
use App\Models\Shop;
use App\Models\Timesheet;
use App\Models\User;
use App\Support\CompanyPlanRows;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * The task board on an agency's projects (agency round, A1): a list, a board
 * and "My tasks"; hours logged against a task; a role limited to its own
 * projects sees only their tasks; and the board is a plan row that starts
 * unticked on the plans there were.
 */
class ProjectTasksTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Employee $ayesha;

    protected Employee $bilal;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'designation' => 'Developer', 'rate' => 208000, 'joined_on' => '2026-01-01']);
        $this->bilal = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'rate' => 104000, 'joined_on' => '2026-01-01']);
        $this->project = $this->startProject('Online store');
    }

    protected function startProject(string $name): Project
    {
        return Projects::create($this->shop->id, $this->client->id, $name, null, null, null, [['title' => 'All', 'amount' => 1000]], $this->owner->id);
    }

    protected function task(string $title, array $data = [], ?Project $project = null): ProjectTask
    {
        return ProjectTasks::save($project ?? $this->project, null, ['title' => $title] + $data, $this->owner->id);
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

    public function test_a_task_is_added_changed_moved_and_removed(): void
    {
        Volt::test('tasks.index')->call('open')->set('projectId', (string) $this->project->id)->set('title', 'Home page')
            ->set('employeeId', (string) $this->ayesha->id)->set('dueOn', '2026-12-12')->set('details', 'Mobile first')->call('save')->assertHasNoErrors()
            ->assertSee('Home page')->assertSee('12 Dec 2026');

        $task = ProjectTask::sole();
        $this->assertSame([$this->project->id, $this->ayesha->id, TaskStatus::ToDo, 'Mobile first', $this->owner->id], [$task->project_id, $task->employee_id, $task->status, $task->details, $task->user_id]);
        $this->assertSame([$this->ayesha->id], $this->project->members()->pluck('employees.id')->all(), 'Given a task, she is on the team.');

        Volt::test('tasks.index')->call('open', $task->id)->assertSet('title', 'Home page')->assertSet('dueOn', '2026-12-12')
            ->set('title', 'Home and contact pages')->set('employeeId', '')->set('status', 'in_progress')->call('save')->assertHasNoErrors();
        $this->assertSame(['Home and contact pages', null, TaskStatus::InProgress], [$task->fresh()->title, $task->fresh()->employee_id, $task->fresh()->status]);

        Volt::test('tasks.index')->call('move', $task->id, 'done');
        $this->assertNotNull($task->fresh()->done_at);
        Volt::test('tasks.index')->call('move', $task->id, 'todo');
        $this->assertNull($task->fresh()->done_at);

        Volt::test('tasks.index')->call('remove', $task->id)->assertHasNoErrors();
        $this->assertSame(0, ProjectTask::count());
    }

    public function test_what_a_task_needs(): void
    {
        $page = Volt::test('tasks.index')->call('open')->set('title', 'X')->call('save')->assertHasErrors('projectId');
        $page->set('projectId', (string) $this->project->id)->set('title', ' ')->call('save')->assertHasErrors('title')->assertHasNoErrors('projectId');
        $page->set('title', 'X')->set('dueOn', '2026-02-31')->call('save')->assertHasErrors('dueOn');

        // Nobody from another business, and nobody who has left; but someone who leaves keeps the task they had.
        $stranger = Employee::withoutGlobalScopes()->create(['shop_id' => Shop::create(['name' => 'Elsewhere'])->id, 'name' => 'Stranger', 'rate' => 1]);
        $page->set('dueOn', '')->set('employeeId', (string) $stranger->id)->call('save')->assertHasErrors('employeeId');
        $task = $this->task('Hers', ['employeeId' => $this->bilal->id]);
        $this->bilal->update(['is_active' => false]);
        $page->set('employeeId', (string) $this->bilal->id)->call('save')->assertHasErrors('employeeId');
        Volt::test('tasks.index')->call('open', $task->id)->set('title', 'His')->call('save')->assertHasNoErrors();
        $this->assertSame(['His', $this->bilal->id], [$task->fresh()->title, $task->fresh()->employee_id]);
        $this->assertSame(1, ProjectTask::count());
    }

    public function test_the_board_has_a_column_for_each_status(): void
    {
        $this->task('Plan it');
        $this->task('Build it', ['status' => 'in_progress']);
        $this->task('Ship it', ['status' => 'done']);

        $page = Volt::test('tasks.index', ['view' => 'board'])->assertSeeInOrder(['data-column="todo"', 'Plan it', 'data-column="in_progress"', 'Build it', 'data-column="done"', 'Ship it'], false);
        $page->call('move', ProjectTask::where('title', 'Plan it')->value('id'), 'done');
        Volt::test('tasks.index', ['view' => 'board'])->assertSeeInOrder(['data-column="in_progress"', 'Build it', 'data-column="done"', 'Plan it'], false);
        $page->call('move', ProjectTask::first()->id, 'nonsense')->assertNotFound();

        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('2 of 3 done')->assertSee('Open the board');
    }

    public function test_the_list_filters_and_flags_late_tasks_by_the_day_in_pakistan(): void
    {
        $other = $this->startProject('Brand film');
        $this->task('Late one', ['dueOn' => '2026-12-09', 'employeeId' => $this->ayesha->id]);
        $this->task('Finished late', ['dueOn' => '2026-12-09', 'status' => 'done']);
        $this->task('Other project', [], $other);

        Volt::test('tasks.index')->assertSeeInOrder(['Late one', 'Other project'])->assertSeeHtml('data-late')->assertDontSee('Finished late');
        Volt::test('tasks.index')->set('statusFilter', 'done')->assertSee('Finished late')->assertDontSeeHtml('data-late')->assertDontSee('Late one');
        Volt::test('tasks.index')->set('projectFilter', (string) $other->id)->assertSee('Other project')->assertDontSee('Late one');
        Volt::test('tasks.index')->set('employeeFilter', 'none')->assertSee('Other project')->assertDontSee('Late one');
        Volt::test('tasks.index')->set('employeeFilter', (string) $this->ayesha->id)->assertSee('Late one')->assertDontSee('Other project');

        // 1 am on the 11th in Pakistan is still the 10th in UTC: due on the 10th is late.
        $task = $this->task('Due today', ['dueOn' => '2026-12-10']);
        $this->assertFalse($task->isLate());
        Carbon::setTestNow('2026-12-10 20:00:00');
        $this->assertTrue($task->isLate());
    }

    public function test_my_tasks_are_the_ones_given_to_the_signed_in_person(): void
    {
        $this->task('For Ayesha', ['employeeId' => $this->ayesha->id]);
        $this->task('For Bilal', ['employeeId' => $this->bilal->id]);

        // The owner has no staff record: the list first, and a plain word on My tasks.
        Volt::test('tasks.index')->assertSet('view', 'list')->assertSee('For Ayesha')->assertSee('For Bilal')->assertSeeHtml('data-task-hours')
            ->set('view', 'mine')->assertSee('linked to a staff record')->assertDontSee('For Ayesha');

        $this->staff(['projects']);
        Volt::test('tasks.index')->assertSet('view', 'mine')->assertSee('For Ayesha')->assertDontSee('For Bilal')
            // What a colleague has worked is for Sales and Payroll.
            ->set('view', 'list')->assertSee('For Bilal')->assertDontSeeHtml('data-task-hours');
        Volt::test('tasks.index')->call('open')->assertSet('employeeId', (string) $this->ayesha->id);
    }

    public function test_a_role_limited_to_its_own_projects_sees_only_their_tasks(): void
    {
        $other = $this->startProject('Secret film');
        $hidden = $this->task('Hidden task', ['employeeId' => $this->bilal->id], $other);
        $this->staff(['projects'], ownOnly: true);
        Volt::test('tasks.index')->set('view', 'list')->assertDontSee('Hidden task')->assertDontSee('Secret film')->assertDontSee('Online store');

        // Giving her a task shows her the project and everyone's tasks on it.
        $mine = $this->task('Her task', ['employeeId' => $this->ayesha->id]);
        $this->task('Next to hers', ['employeeId' => $this->bilal->id]);
        Volt::test('tasks.index')->assertSee('Her task')->set('view', 'list')->assertSee('Next to hers')->assertDontSee('Hidden task')
            ->set('view', 'board')->assertSee('Next to hers')->assertDontSee('Hidden task')
            ->set('projectFilter', (string) $other->id)->assertDontSee('Hidden task')->assertDontSee('Secret film');

        foreach ([['open', $hidden->id], ['move', $hidden->id, 'done'], ['remove', $hidden->id]] as $call) {
            try {
                Volt::test('tasks.index')->call(...$call);
                $this->fail($call[0].' reached a hidden task.');
            } catch (ModelNotFoundException) {
                // Not found is the point.
            }
        }

        $page = Volt::test('tasks.index')->call('open')->set('title', 'Slipped in')->set('projectId', (string) $other->id)->call('save')->assertHasErrors('projectId');
        $this->assertSame([TaskStatus::ToDo, 3], [$hidden->fresh()->status, ProjectTask::count()]);

        // Hers to move, not to remove: the owner added it.
        Volt::test('tasks.index')->call('move', $mine->id, 'done')->assertHasNoErrors();
        Volt::test('tasks.index')->call('remove', $mine->id)->assertForbidden();
        $page->set('projectId', (string) $this->project->id)->call('save')->assertHasNoErrors();
        Volt::test('tasks.index')->call('remove', ProjectTask::where('title', 'Slipped in')->value('id'))->assertHasNoErrors();
        $this->assertSame(3, ProjectTask::count());
    }

    public function test_someone_taken_off_the_team_does_not_come_back_by_an_edit(): void
    {
        $task = $this->task('Hers', ['employeeId' => $this->ayesha->id]);
        Projects::setTeam($this->project, []);

        ProjectTasks::save($this->project, $task->fresh(), ['title' => 'Still hers', 'employeeId' => $this->ayesha->id], $this->owner->id);
        $this->assertSame(0, $this->project->members()->count());
    }

    public function test_hours_go_on_a_task_a_milestone_or_both(): void
    {
        $task = $this->task('Home page', ['employeeId' => $this->ayesha->id]);
        $other = $this->task('Elsewhere', [], $this->startProject('Brand film'));

        $this->get(route('timesheets.index', ['project' => $this->project->id, 'task' => $task->id]))->assertOk()->assertSee('Home page');
        Livewire::withQueryParams(['project' => $this->project->id, 'task' => $task->id])->test('timesheets.index')->assertSet('taskId', (string) $task->id)
            ->set('employeeId', (string) $this->ayesha->id)->set('milestoneId', (string) $this->project->milestones[0]->id)->set('hours', '3.5')->call('log')->assertHasNoErrors();
        $entry = Timesheet::sole();
        $this->assertSame([$task->id, $this->project->milestones[0]->id], [$entry->project_task_id, $entry->project_milestone_id]);
        Volt::test('tasks.index')->assertSeeInOrder(['Home page', '3.5']);

        // Changing the project clears the task; another project's is refused.
        Livewire::withQueryParams(['project' => $this->project->id, 'task' => $task->id])->test('timesheets.index')->set('projectId', (string) $other->project_id)->assertSet('taskId', '');

        try {
            Timesheets::log($this->shop->id, $this->ayesha->id, $this->project->id, null, '2026-12-09', 1, null, null, $other->id);
            $this->fail('Another project’s task was taken.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('taskId', $e->errors());
        }

        // Removing the task keeps its hours on the project.
        ProjectTasks::remove($task);
        $this->assertSame([$this->project->id, null, 3.5], [$entry->fresh()->project_id, $entry->fresh()->project_task_id, (float) $entry->fresh()->hours]);
        $this->assertSame(3.5, Projects::profit($this->project)['hours']);
    }

    public function test_a_closed_project_keeps_its_tasks_as_they_were(): void
    {
        $task = $this->task('Left over');
        Projects::complete($this->project);

        Volt::test('tasks.index')->assertDontSee('Left over')->set('projectFilter', (string) $this->project->id)->assertSee('Left over')
            ->call('move', $task->id, 'done')->assertHasErrors('task');
        Volt::test('tasks.index')->call('open', $task->id)->set('title', 'Changed')->call('save')->assertHasErrors('task');
        Volt::test('tasks.index')->call('remove', $task->id)->assertHasErrors('task');
        $this->assertSame(['Left over', TaskStatus::ToDo], [$task->fresh()->title, $task->fresh()->status]);
    }

    public function test_the_board_is_a_plan_row_an_admin_ticks(): void
    {
        $plan = Plan::create(['business_group' => BusinessGroup::Company, 'name' => 'Company basic', 'price' => 3000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => [], 'feature_flags' => ['tool:projects' => true, 'tool:project_tasks' => false], 'trial_days' => 0, 'is_active' => true]);
        $this->task('Kept');
        $this->shop->update(['plan_id' => $plan->id, 'plan_type' => 'monthly', 'subscription_status' => 'active']);

        $this->actingAs(User::find($this->owner->id));
        $this->get(route('tasks.index'))->assertNotFound();
        $this->get(route('projects.show', $this->project))->assertOk()->assertDontSee('data-project-tasks', false)->assertDontSee(route('tasks.index'), false);
        Volt::test('timesheets.index')->set('projectId', (string) $this->project->id)->assertDontSeeHtml('tsTask')->assertDontSee('Kept');

        $plan->update(['feature_flags' => ['tool:projects' => true, 'tool:project_tasks' => true]]);
        $this->actingAs(User::find($this->owner->id));
        $this->get(route('tasks.index'))->assertOk()->assertSee('Kept');

        // Nothing without projects, and nothing for a factory.
        $plan->update(['feature_flags' => ['tool:projects' => false, 'tool:project_tasks' => true]]);
        $this->actingAs(User::find($this->owner->id));
        $this->get(route('tasks.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('tasks.index'), false);
        $this->openCompany('manufacturer');
        $this->assertFalse($this->shop->usesTool(CompanyTool::Tasks));
    }

    public function test_the_migration_unticks_it_on_the_company_plans_there_were(): void
    {
        $row = fn (string $group, array $flags) => DB::table('plans')->insertGetId(['business_group' => $group, 'name' => $group.uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => json_encode($flags), 'trial_days' => 0, 'is_active' => 1]);
        $old = $row('company', ['tool:projects' => true]);
        $ticked = $row('company', ['tool:project_tasks' => true]);
        $food = $row('food', ['tool:tables' => true]);

        CompanyPlanRows::untick('tool:project_tasks');

        $flags = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true);
        $this->assertEquals(['tool:projects' => true, 'tool:project_tasks' => false], $flags($old));
        $this->assertSame(['tool:project_tasks' => true], $flags($ticked));
        $this->assertSame(['tool:tables' => true], $flags($food));
    }
}
