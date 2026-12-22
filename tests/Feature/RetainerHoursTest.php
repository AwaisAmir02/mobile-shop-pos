<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\Projects;
use App\Actions\Retainers;
use App\Actions\Timesheets;
use App\Enums\RetainerStatus;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Retainer;
use App\Models\RetainerExtra;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Timesheet;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * A retainer's hours (agency round A5): a monthly allowance with no rollover
 * unless switched on, hours over it charged only once staff approve and then
 * on the next invoice, and what the retainer has made.
 */
class RetainerHoursTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private Employee $ayesha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->ayesha = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'rate' => 208000, 'joined_on' => '2026-01-01', 'user_id' => $this->owner->id]);
    }

    private function retainer(mixed $rollover = null, ?string $endsOn = null, ?string $currency = null): Retainer
    {
        return Retainers::save(null, $this->shop->id, $this->client->id, 'Social media', 60000, 5, '2026-12-01', $endsOn, $this->owner->id, $currency, $currency ? 280 : null, 20, 2000, $rollover);
    }

    private function log(Retainer $retainer, string $day, float $hours): Timesheet
    {
        return Timesheets::log($this->shop->id, $this->ayesha->id, null, null, $day, $hours, null, $this->owner->id, null, $retainer->id);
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

    private function month(Retainer $retainer, string $period): array
    {
        return array_intersect_key(Retainers::months($retainer->fresh())[$period], array_flip(['included', 'carried', 'used', 'left', 'over']));
    }

    public function test_unused_hours_do_not_roll_over_unless_switched_on_and_then_only_so_far(): void
    {
        $plain = $this->retainer();
        $rolls = $this->retainer(5);
        Retainers::billDue();
        $this->log($plain, '2026-12-09', 8);
        $this->log($rolls, '2026-12-08', 8);
        $this->assertSame(['included' => 20.0, 'carried' => 0.0, 'used' => 8.0, 'left' => 12.0, 'over' => 0.0], $this->month($rolls, '2026-12'));

        // January: 12 were left, 5 at most come over. 6 used: the 5 first, so 1 of January's own.
        Carbon::setTestNow('2027-01-20 08:00:00');
        Retainers::billDue();
        $this->log($rolls, '2027-01-10', 6);
        $this->assertSame([0.0, 5.0], [$this->month($plain, '2027-01')['carried'], $this->month($rolls, '2027-01')['carried']]);

        // February: 5 again, from January's own 19, never 5 + 5. January unbilled would pass nothing on.
        Carbon::setTestNow('2027-02-20 08:00:00');
        $this->assertSame(5.0, $this->month($rolls, '2027-02')['carried']);
        CancelSale::handle($rolls->bills()->where('period', '2027-01')->sole()->sale, $this->owner->id, 'Not agreed');
        $this->assertSame(0.0, $this->month($rolls, '2027-02')['carried']);
    }

    public function test_hours_over_are_charged_only_once_approved_and_go_on_the_next_invoice(): void
    {
        $retainer = $this->retainer();
        Retainers::billDue();
        $this->log($retainer, '2026-12-08', 15);
        $entry = $this->log($retainer, '2026-12-09', 10);
        $this->assertSame(5.0, $this->month($retainer, '2026-12')['over']);
        $this->refused(fn () => Retainers::decideExtra($retainer, '2026-12', 5, 2000, $this->owner->id), 'extraHours'); // not over yet

        // January's invoice goes out before anyone decides: the fee only.
        Carbon::setTestNow('2027-01-05 01:00:00');
        Retainers::billDue();
        $this->assertSame(60000.0, (float) Sale::latest('id')->first()->total);

        $this->refused(fn () => Retainers::decideExtra($retainer, '2026-12', 6, 2000, $this->owner->id), 'extraHours');
        $this->refused(fn () => Retainers::decideExtra($retainer, '2026-12', 5, '', $this->owner->id), 'extraRate');
        $this->refused(fn () => Retainers::decideExtra($retainer, '2027-01', 1, 2000, $this->owner->id), 'extraHours');
        $extra = Retainers::decideExtra($retainer, '2026-12', 4, 2500, $this->owner->id);
        $this->refused(fn () => Retainers::decideExtra($retainer, '2026-12', 1, 2500, $this->owner->id), 'extraHours');

        // December is settled: its hours stay as they are, unless the decision is undone.
        $this->refused(fn () => $this->log($retainer, '2026-12-20', 1), 'workedOn');
        $this->refused(fn () => Timesheets::remove($entry), 'timesheet');
        $this->refused(fn () => Retainers::billExtras($retainer, $this->owner->id), 'retainer'); // the next invoice is coming
        $this->refused(fn () => Retainers::save($retainer, $this->shop->id, $this->client->id, 'Social media', 500, 5, '2026-12-01', null, $this->owner->id, 'USD', 280, 20), 'currency');

        Carbon::setTestNow('2027-02-05 01:00:00');
        Retainers::billDue();
        $february = $extra->fresh()->sale;
        $this->assertSame(70000.0, (float) $february->total);
        $this->assertSame(['Social media - Feb 2027', 'Social media - 4 extra hours in Dec 2026 at Rs 2,500.00'], $february->items->pluck('product_name')->all());
        $this->refused(fn () => Retainers::undoExtra($extra), 'retainer');

        // Cancelled, they wait for the next invoice; that month billed again takes them.
        CancelSale::handle($february, $this->owner->id, 'Wrong');
        $this->assertNull($extra->fresh()->sale_id);
        $again = Retainers::billAgain($retainer->bills()->where('period', '2027-02')->sole(), $this->owner->id);
        $this->assertSame([$again->id, 70000.0], [$extra->fresh()->sale_id, (float) $again->total]);
        Carbon::setTestNow('2027-03-05 01:00:00');
        Retainers::billDue();
        $this->assertSame(60000.0, (float) Sale::latest('id')->first()->total, 'Charged once.');
    }

    public function test_a_retainer_that_ends_bills_its_last_extra_hours_on_their_own(): void
    {
        $retainer = $this->retainer(null, '2026-12-31', 'USD');
        Retainers::billDue();
        $this->log($retainer, '2026-12-08', 13);
        $this->log($retainer, '2026-12-09', 10);
        $this->refused(fn () => Timesheets::log($this->shop->id, $this->ayesha->id, null, null, '2026-11-30', 1, null, $this->owner->id, null, $retainer->id), 'workedOn');

        Retainers::setStatus($retainer->fresh(), RetainerStatus::Ended);
        $this->refused(fn () => $this->log($retainer, '2026-12-10', 1), 'projectId');
        Retainers::decideExtra($retainer, '2026-12', 3, 20, $this->owner->id);
        $sale = Retainers::billExtras($retainer->fresh(), $this->owner->id);
        // $60 at 280.
        $this->assertSame(['USD', 60.0, 16800.0, 0.0], [$sale->currency->value, (float) $sale->foreign_total, (float) $sale->total, (float) $sale->tax_amount]);
        $this->refused(fn () => Retainers::billExtras($retainer->fresh(), $this->owner->id), 'retainer');
    }

    public function test_changing_the_terms_leaves_months_already_billed_alone(): void
    {
        $retainer = $this->retainer();
        Retainers::billDue();
        Retainers::save($retainer, $this->shop->id, $this->client->id, 'Social media', 30000, 5, '2026-12-01', null, $this->owner->id, null, null, 10, 2000);
        Carbon::setTestNow('2027-01-10 08:00:00');
        $this->assertSame([20.0, 10.0], [$this->month($retainer, '2026-12')['included'], $this->month($retainer, '2027-01')['included']]);

        $this->refused(fn () => Retainers::save($retainer, $this->shop->id, $this->client->id, 'Social media', 30000, 5, '2026-12-01', null, $this->owner->id, null, null, 10, 2000, 11), 'rolloverHours');
        // Off: nothing is counted, and nothing changes in what it bills.
        Retainers::save($retainer, $this->shop->id, $this->client->id, 'Social media', 30000, 5, '2026-12-01', null, $this->owner->id);
        $this->assertSame([], Retainers::months($retainer->fresh()));
    }

    public function test_the_screens_and_what_a_retainer_made(): void
    {
        Volt::test('retainers.index')->call('openForm')
            ->set('customerId', (string) $this->client->id)->set('name', 'Social media')->set('amount', '60000')->set('billDay', '5')->set('startsOn', '2026-12-01')
            ->set('includedHours', '20')->set('hourlyRate', '2000')->set('rolloverHours', '5')->call('save')->assertHasNoErrors();
        $retainer = Retainer::sole();
        $this->assertSame(['20.00', '2000.00', '5.00', '2026-12'], [$retainer->included_hours, $retainer->hourly_rate, $retainer->rollover_hours, $retainer->hours_since]);
        Retainers::billDue();

        $sheet = Volt::test('timesheets.index')->assertSee('Project or retainer')->set('employeeId', (string) $this->ayesha->id)->set('projectId', 'r'.$retainer->id);
        $sheet->set('workedOn', '2026-12-08')->set('hours', '20')->call('log')->assertHasNoErrors();
        $sheet->set('workedOn', '2026-12-09')->set('hours', '3')->call('log')->assertHasNoErrors()->set('projectFilter', 'r'.$retainer->id)->assertSee('Social media');
        Volt::test('expenses.index')->set('description', 'Boosted posts')->set('amount', '5000')->set('expenseDate', '2026-12-09')->set('paidFrom', 'cash')->set('projectId', 'r'.$retainer->id)->call('save')->assertHasNoErrors();
        $this->assertSame([$retainer->id, null], [Expense::sole()->retainer_id, Expense::sole()->project_id]);

        // Rs 60,000 billed, 23 hours at Rs 1,000 and Rs 5,000 spent.
        $this->assertSame([60000.0, 23000.0, 5000.0, 32000.0], array_values(array_intersect_key(Retainers::profit($retainer), array_flip(['billed', 'labour', 'expenses', 'profit']))));
        $this->get(route('retainers.index'))->assertOk()->assertSee('23 of 20 hours used')->assertSee('3 over')->assertSee('Rs 32,000.00')->assertDontSee('To decide');
        $this->get(route('reports.project-profit'))->assertOk()->assertSeeInOrder(['Social media', 'Rs 60,000.00', 'Rs 32,000.00']);

        Carbon::setTestNow('2027-01-03 08:00:00');
        $page = Volt::test('retainers.index')->assertSee('To decide')->assertSee('3 hours over')
            ->call('openExtra', $retainer->id, '2026-12')->assertSet('extraHours', '3')->assertSet('extraRate', '2000')
            ->call('decideExtra', true)->assertHasNoErrors()->assertSee('on the next invoice');
        $page->call('undoExtra', RetainerExtra::sole()->id)->assertSee('To decide');
        $page->call('openExtra', $retainer->id, '2026-12')->call('decideExtra', false)->assertSee('not charged');
        $this->assertSame(['0.00', null], [RetainerExtra::sole()->hours, RetainerExtra::sole()->rate]);
    }

    public function test_a_role_limited_to_its_own_projects_sees_no_retainers(): void
    {
        $retainer = $this->retainer();
        Projects::create($this->shop->id, $this->client->id, 'Website', null, null, null, [['title' => 'All', 'amount' => 1000]], $this->owner->id);
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Designer', 'permissions' => ['projects'], 'own_projects_only' => true]);
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $staff = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'rate' => 100000, 'joined_on' => '2026-01-01', 'user_id' => $user->id]);
        $this->actingAs($user);

        Volt::test('timesheets.index')->assertDontSee('Social media')->set('projectId', 'r'.$retainer->id)->set('hours', '2')->call('log')->assertHasErrors('projectId');
        $role->update(['own_projects_only' => false]);
        $this->actingAs($user->fresh());
        Volt::test('timesheets.index')->assertSee('Social media')->assertDontSee('60,000')->set('projectId', 'r'.$retainer->id)->set('hours', '2')->call('log')->assertHasNoErrors();
        $this->assertSame($staff->id, Timesheet::sole()->employee_id);
    }
}
