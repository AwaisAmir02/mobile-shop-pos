<?php

namespace Tests\Feature;

use App\Actions\Projects;
use App\Actions\Timesheets;
use App\Models\Employee;
use App\Models\ProjectTask;
use App\Models\Role;
use App\Models\Timesheet;
use App\Models\User;
use App\ReportQueries\StaffUtilisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency's staff utilisation (StaffUtilisation): available hours from
 * working days and the hours a day, logged, chargeable and idle, and load.
 * Today is Thursday 10 Dec 2026: 1 to 10 Dec has 9 days Monday to Saturday.
 */
class StaffUtilisationTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Employee $ayesha;

    protected Employee $bilal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'designation' => 'Developer', 'rate' => 208000, 'joined_on' => '2026-01-01']);
        $this->bilal = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'designation' => 'Designer', 'rate' => 100000, 'joined_on' => '2026-12-08']);
        $store = Projects::create($this->shop->id, $this->client->id, 'Online store', '2026-12-01', null, null, [['title' => 'Build', 'amount' => 100000]], $this->owner->id);
        $app = Projects::create($this->shop->id, $this->client->id, 'App', '2026-12-01', null, null, [['title' => 'Build', 'amount' => 100000]], $this->owner->id);

        Timesheets::log($this->shop->id, $this->ayesha->id, $store->id, null, '2026-12-02', 8, null, $this->owner->id);
        Timesheets::log($this->shop->id, $this->ayesha->id, $app->id, null, '2026-12-03', 6, null, $this->owner->id);
        Timesheet::where('employee_id', $this->ayesha->id)->where('worked_on', '2026-12-03')->update(['is_chargeable' => false]);
        Timesheets::log($this->shop->id, $this->bilal->id, $store->id, null, '2026-12-09', 4, null, $this->owner->id);
        Timesheets::log($this->shop->id, $this->ayesha->id, $store->id, null, '2026-11-30', 8, null, $this->owner->id);
        ProjectTask::create(['shop_id' => $this->shop->id, 'project_id' => $store->id, 'employee_id' => $this->ayesha->id, 'title' => 'Checkout']);
        ProjectTask::create(['shop_id' => $this->shop->id, 'project_id' => $store->id, 'employee_id' => $this->ayesha->id, 'title' => 'Logo', 'status' => 'done']);
    }

    public function test_each_person_gets_available_logged_chargeable_idle_and_load(): void
    {
        $report = new StaffUtilisation('2026-12-01', '2026-12-10');
        $rows = collect($report->rows())->keyBy(fn ($row) => $row['employee']->name);

        $ayesha = $rows['Ayesha'];
        $this->assertSame([72.0, 14.0, 8.0, 6.0, 58.0, 19.4, 11.1, 2, 1], [
            $ayesha['available'], $ayesha['logged'], $ayesha['chargeable'], $ayesha['other'], $ayesha['idle'],
            $ayesha['utilisation'], $ayesha['billable'], $ayesha['projects'], $ayesha['openTasks'],
        ]);

        // Joined on the 8th: three working days.
        $this->assertSame([24.0, 4.0, 20.0, 1], [$rows['Bilal']['available'], $rows['Bilal']['logged'], $rows['Bilal']['idle'], $rows['Bilal']['projects']]);
        $this->assertSame('Ayesha', $report->rows()[0]['employee']->name, 'Busiest first.');

        $totals = $report->totals($report->rows());
        $this->assertSame([96.0, 18.0, 12.0, 78.0, 18.8], [$totals['available'], $totals['logged'], $totals['chargeable'], $totals['idle'], $totals['utilisation']]);

        // Monday to Friday at 7 hours: 8 days for Ayesha.
        $short = collect((new StaffUtilisation('2026-12-01', '2026-12-10', 7, [1, 2, 3, 4, 5]))->rows())->firstWhere('employee.name', 'Ayesha');
        $this->assertSame(56.0, $short['available']);
    }

    public function test_the_report_opens_from_the_hub_and_not_for_someone_limited_to_their_own_projects(): void
    {
        $this->get('/reports')->assertOk()->assertSee(route('reports.staff-utilisation'));
        $this->get('/reports/staff-utilisation')->assertOk()->assertSee('Ayesha')->assertSee('58 h');
        Volt::test('reports.staff-utilisation')->set('week', '5')->set('hoursPerDay', '7')->assertSee('56 h available');

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Team', 'permissions' => ['reports', 'projects'], 'own_projects_only' => true]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]));
        $this->get('/reports')->assertOk()->assertDontSee(route('reports.staff-utilisation'));
        $this->get('/reports/staff-utilisation')->assertForbidden();

        $this->openCompany('manufacturer');
        $this->get('/reports/staff-utilisation')->assertNotFound();
    }
}
