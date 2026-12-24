<?php

namespace Tests\Feature;

use App\Actions\Appointments;
use App\Actions\Leaves;
use App\Actions\Payroll;
use App\Actions\StaffAttendance;
use App\Enums\BusinessGroup;
use App\Enums\CheckInSource;
use App\Enums\LeaveStatus;
use App\Enums\SalaryType;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payslip;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Support\BookingSlots;
use App\Support\BookingSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/**
 * Staff leave: the shop's own leave types and yearly days, asking (by the
 * staff member or for them), approving against what is left, and approved
 * leave showing on attendance, keeping them off bookings and counting
 * towards a daily wage when paid.
 */
class StaffLeaveTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected LeaveType $annual;

    protected LeaveType $unpaid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('salon', ['payroll_enabled' => true]);
        $this->actingAs($this->owner);
        $this->annual = Leaves::saveType($this->shop->id, ['name' => 'Annual', 'days_per_year' => 3, 'is_paid' => true]);
        $this->unpaid = Leaves::saveType($this->shop->id, ['name' => 'Unpaid', 'days_per_year' => null, 'is_paid' => false]);
    }

    protected function ask(LeaveType $type, string $from, ?string $to = null, bool $half = false): LeaveRequest
    {
        return Leaves::request($this->ali, ['leave_type_id' => $type->id, 'from_date' => $from, 'to_date' => $to, 'half_day' => $half], $this->owner);
    }

    public function test_approving_counts_against_the_years_days_and_refuses_more_than_is_left(): void
    {
        $leave = Leaves::approve($this->ask($this->annual, '2026-11-16', '2026-11-17'), $this->owner);
        $this->assertSame(LeaveStatus::Approved, $leave->status);
        $this->assertSame(1.0, Leaves::balance($this->ali, $this->annual, 2026));

        $tooLong = $this->ask($this->annual, '2026-11-23', '2026-11-24');
        try {
            Leaves::approve($tooLong, $this->owner);
            $this->fail('Two days with one left should be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('1 day of Annual left', collect($e->errors())->flatten()->first());
        }

        Leaves::setAllowance($this->ali, $this->annual, 2026, 5);
        Leaves::approve($tooLong->fresh(), $this->owner);
        $this->assertSame(1.0, Leaves::balance($this->ali, $this->annual, 2026));
        $this->assertNull(Leaves::balance($this->ali, $this->unpaid, 2026), 'A type with no yearly days has no limit');
    }

    public function test_requests_are_checked(): void
    {
        $this->ask($this->annual, '2026-11-16', '2026-11-18');

        foreach ([
            'from_date' => fn () => $this->ask($this->unpaid, '2026-11-18'),
            'half_day' => fn () => $this->ask($this->unpaid, '2026-11-20', '2026-11-21', true),
            'to_date' => fn () => $this->ask($this->unpaid, '2026-12-31', '2027-01-02'),
        ] as $key => $attempt) {
            try {
                $attempt();
                $this->fail('Should refuse: '.$key);
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $half = $this->ask($this->unpaid, '2026-11-25', null, true);
        $this->assertSame('0.5', rtrim(rtrim((string) $half->days, '0'), '.'));
    }

    public function test_rejected_and_cancelled_leave_frees_the_days_and_started_leave_cant_be_called_off(): void
    {
        $rejected = Leaves::reject($this->ask($this->annual, '2026-11-16'), 'Busy week', $this->owner);
        $this->assertSame([LeaveStatus::Rejected, 'Busy week'], [$rejected->status, $rejected->decision_note]);

        $cancelled = Leaves::cancel(Leaves::approve($this->ask($this->annual, '2026-11-16'), $this->owner), $this->owner);
        $this->assertSame(LeaveStatus::Cancelled, $cancelled->status);
        $this->assertSame(3.0, Leaves::balance($this->ali, $this->annual, 2026));

        $started = Leaves::approve($this->ask($this->annual, '2026-11-10'), $this->owner);
        $this->expectException(ValidationException::class);
        Leaves::cancel($started, $this->owner);
    }

    public function test_approved_leave_shows_on_attendance_and_keeps_them_off_bookings(): void
    {
        Leaves::approve($this->ask($this->annual, '2026-11-12'), $this->owner);
        $this->ask($this->annual, '2026-11-13');

        $day = StaffAttendance::day($this->shop->id, '2026-11-12');
        $this->assertSame('Annual', $day->firstWhere('employee.id', $this->ali->id)['leave']);
        $this->assertNull($day->firstWhere('employee.id', $this->sara->id)['leave']);
        $this->assertNull(StaffAttendance::day($this->shop->id, '2026-11-13')->firstWhere('employee.id', $this->ali->id)['leave'], 'Only approved leave counts');

        $open = fn ($who) => collect(BookingSlots::forDay($this->shop, $this->haircut, CarbonImmutable::parse('2026-11-12', BookingSettings::TIMEZONE), $who->id))
            ->where('open', true)->count();
        $this->assertSame(0, $open($this->ali));
        $this->assertGreaterThan(0, $open($this->sara));

        $fields = ['customer_id' => $this->client->id, 'employee_id' => $this->ali->id, 'date' => '2026-11-12', 'time' => '15:00'];
        try {
            Appointments::book($fields, [['service_item_id' => $this->haircut->id]], $this->shop->id, $this->owner->id);
            $this->fail('Booking someone on leave should be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('leave', strtolower(collect($e->errors())->flatten()->first()));
        }

        $booked = Appointments::book(['date' => '2026-11-11'] + $fields, [['service_item_id' => $this->haircut->id]], $this->shop->id, $this->owner->id);
        $this->expectException(ValidationException::class);
        Appointments::reschedule($booked, '2026-11-12', '15:00', $this->ali->id);
    }

    public function test_paid_leave_counts_towards_a_daily_wage_and_unpaid_leave_does_not(): void
    {
        $this->ali->update(['salary_type' => SalaryType::Daily, 'rate' => 1000]);
        StaffAttendance::punch($this->ali, CheckInSource::Desk, Carbon::parse('2026-11-03 09:00', 'Asia/Karachi'));
        Leaves::approve($this->ask($this->annual, '2026-11-16', '2026-11-17'), $this->owner);
        Leaves::approve($this->ask($this->unpaid, '2026-11-18', '2026-11-20'), $this->owner);

        Payroll::generate($this->shop->id, '2026-11', null, $this->owner->id);

        $this->assertSame('3.00', (string) Payslip::where('employee_id', $this->ali->id)->sole()->days, 'One day present plus two of paid leave');
    }

    public function test_a_plan_can_leave_staff_leave_out_and_its_links_go_with_it(): void
    {
        $this->get(route('leave.index'))->assertOk();
        $this->get(route('staff-attendance.index'))->assertOk()->assertSee(route('leave.index'), false);

        $plan = Plan::create(['business_group' => BusinessGroup::SalonFitness, 'name' => 'No leave', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:staff_leave' => false], 'trial_days' => 0, 'is_active' => true]);
        $this->shop->forceFill(['plan_id' => $plan->id])->save();
        $this->owner->unsetRelation('shop');

        $this->get(route('leave.index'))->assertNotFound();
        $this->get(route('leave.mine'))->assertNotFound();
        $this->get(route('staff-attendance.index'))->assertOk()->assertDontSee(route('leave.index'), false);
        $this->get(route('payroll.employees'))->assertOk()->assertDontSee(route('leave.index'), false);
    }

    public function test_the_screens_ask_approve_and_show_my_own_leave(): void
    {
        Volt::test('leave.index')->assertOk()->assertSee('Annual')
            ->call('openRequest')->set('employeeId', (string) $this->ali->id)->set('form.leave_type_id', (string) $this->annual->id)
            ->set('form.from_date', '2026-11-20')->call('saveRequest')->assertHasNoErrors();
        $request = LeaveRequest::sole();

        Volt::test('leave.index')->assertSee('Ali')->call('approve', $request->id)->assertHasNoErrors();
        $this->assertSame(LeaveStatus::Approved, $request->fresh()->status);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Stylist', 'permissions' => ['sales']]);
        $staff = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->ali->update(['user_id' => $staff->id]);
        $this->actingAs($staff);
        $this->get(route('leave.index'))->assertForbidden();
        $this->get(route('leave.mine'))->assertOk()->assertSee('Annual')->assertSee('2 days');

        Volt::test('leave.mine')->set('form.leave_type_id', (string) $this->annual->id)->set('form.from_date', '2026-11-27')->call('ask')->assertHasNoErrors();
        $this->assertSame(LeaveStatus::Pending, LeaveRequest::latest('id')->first()->status);
        $this->assertSame($staff->id, LeaveRequest::latest('id')->first()->requested_by);
    }
}
