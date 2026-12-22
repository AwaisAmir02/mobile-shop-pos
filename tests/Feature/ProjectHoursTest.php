<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\ProjectHours;
use App\Actions\Projects;
use App\Actions\SalesTaxSettings;
use App\Actions\Timesheets;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectHourBill;
use App\Models\Sale;
use App\Models\Timesheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Plain hourly billing on a project (agency round A5), beside its
 * milestones: only hours not on a milestone, only the ones ticked, once.
 */
class ProjectHoursTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private Employee $ayesha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'rate' => 208000, 'joined_on' => '2026-01-01', 'user_id' => $this->owner->id]);
    }

    private function project(array $milestones = [['title' => 'Design', 'amount' => 40000]], ?string $currency = null, mixed $rate = 3000): Project
    {
        return Projects::create($this->shop->id, $this->client->id, 'Online store', null, null, null, $milestones, $this->owner->id, $currency, $currency ? 280 : null, $rate);
    }

    private function log(Project $project, string $day, float $hours, ?int $milestoneId = null): Timesheet
    {
        return Timesheets::log($this->shop->id, $this->ayesha->id, $project->id, $milestoneId, $day, $hours, 'Fixes', $this->owner->id);
    }

    private function refused(\Closure $action, string $key): void
    {
        try {
            $action();
            $this->fail('Should be refused on '.$key);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());
        }
    }

    public function test_chosen_hours_are_billed_once_beside_the_milestones(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 16], null, null);
        $project = $this->project();
        $design = $project->milestones[0];
        $a = $this->log($project, '2026-12-07', 2.5);
        $b = $this->log($project, '2026-12-08', 4);
        $later = $this->log($project, '2026-12-09', 1);
        $onMilestone = $this->log($project, '2026-12-09', 6, $design->id);

        $this->refused(fn () => ProjectHours::bill($project, [], $this->owner->id), 'entries');
        $this->refused(fn () => ProjectHours::bill($project, [$a->id, $onMilestone->id], $this->owner->id), 'entries');
        $this->assertSame(0, Sale::count());

        $sale = ProjectHours::bill($project, [$a->id, $b->id], $this->owner->id);
        // 6.5 hours at Rs 3,000, and 16% sales tax.
        $this->assertSame([22620.0, 3120.0, 22620.0], [(float) $sale->total, (float) $sale->tax_amount, $sale->amountDue()]);
        $this->assertSame('Online store: 6.5 hours at Rs 3,000.00 (07 Dec 2026 to 08 Dec 2026)', $sale->items->sole()->product_name);
        $this->refused(fn () => ProjectHours::bill($project, [$a->id], $this->owner->id), 'entries');
        $this->refused(fn () => Timesheets::remove($a), 'timesheet');
        $this->assertSame([$later->id], ProjectHours::open($project)->pluck('id')->all());

        Projects::billMilestone($design, $this->owner->id);
        $figures = Projects::figures($project);
        $this->assertSame([59500.0, 59500.0, 0.0, 69020.0], [$figures['value'], $figures['billed'], $figures['unbilled'], $figures['due']]);
        $this->assertSame([69020.0, 9520.0, 0.0], [Projects::collected($project)['invoiced'], Projects::collected($project)['tax'], Projects::collected($project)['received']]);
        // Rs 59,500 less 13.5 hours at Rs 1,000.
        $this->assertSame([59500.0, 46000.0], [Projects::profit($project)['billed'], Projects::profit($project)['profit']]);

        CancelSale::handle($sale, $this->owner->id, 'Wrong hours');
        $this->assertSame([0, 3], [ProjectHourBill::count(), ProjectHours::open($project)->count()]);
        $this->assertSame(40000.0, Projects::figures($project)['billed']);
        ProjectHours::bill($project, [$a->id], $this->owner->id);
    }

    public function test_a_project_can_be_hours_only_and_in_dollars(): void
    {
        $this->refused(fn () => $this->project([], null, null), 'milestones');
        $this->refused(fn () => $this->project([], null, -1), 'hourlyRate');
        $project = $this->project([], 'USD', 25);
        $sale = ProjectHours::bill($project, [$this->log($project, '2026-12-08', 4)->id], $this->owner->id, 285);
        $this->assertSame(['USD', 100.0, 28500.0, 0.0], [$sale->currency->value, (float) $sale->foreign_total, (float) $sale->total, (float) $sale->tax_amount]);
        $this->assertSame([100.0, 100.0], [Projects::figures($project)['billed'], Projects::figures($project)['due']]);
        $this->get(route('projects.show', $project))->assertOk()->assertSee('4 hours at USD 25.00');
        $this->get(route('projects.index'))->assertOk()->assertSee('USD 100.00');

        $open = $this->log($project, '2026-12-09', 1);
        Projects::complete($project);
        $this->refused(fn () => ProjectHours::bill($project, [$open->id], $this->owner->id), 'entries');
    }

    public function test_the_project_page_bills_hours_and_lets_some_go(): void
    {
        $project = $this->project(rate: null);
        $a = $this->log($project, '2026-12-08', 4);
        $b = $this->log($project, '2026-12-09', 2);

        $page = Volt::test('projects.show', ['project' => $project])->assertSee('Hours only count as cost')->assertDontSee('data-bill-hours', false);
        $page->call('editHourlyRate')->set('hourlyRate', 'x')->call('saveHourlyRate')->assertHasErrors('hourlyRate');
        $page->set('hourlyRate', '3000')->call('saveHourlyRate')->assertHasNoErrors()->assertSee('6 hours to bill, Rs 18,000.00');

        $page->call('openHours')->assertSet('hourIds', [(string) $a->id, (string) $b->id])->set('hourIds', [(string) $b->id])->assertSee('2 hours, Rs 6,000.00')
            ->call('letHoursGo')->assertHasNoErrors()->assertSee('Not charged (2 h)')->assertSee('4 hours to bill');
        $page->set('hourIds', [(string) $b->id])->call('billHours')->assertHasErrors('entries');
        $page->set('hourIds', [(string) $a->id])->call('billHours')->assertHasNoErrors()->assertSee('4 hours at Rs 3,000.00');
        $this->assertSame(12000.0, (float) Sale::sole()->total);

        $page->call('putHoursBack', $b->id)->assertSee('2 hours to bill');
        $this->get(route('timesheets.index'))->assertOk()->assertSee('Billed');
    }
}
