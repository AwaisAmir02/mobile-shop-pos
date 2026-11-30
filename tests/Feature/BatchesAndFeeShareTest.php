<?php

namespace Tests\Feature;

use App\Actions\Batches;
use App\Actions\CustomerPayments;
use App\Actions\FeeVouchers;
use App\Actions\Payroll;
use App\Actions\Subjects;
use App\Enums\FeeShareBasis;
use App\Enums\FeeShareScope;
use App\Models\Batch;
use App\Models\Employee;
use App\Models\FeeShareLock;
use App\Models\FeeVoucher;
use App\Models\Payslip;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Models\Subject;
use App\Support\FeeShares;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * Academy batches and the teacher's share of fees collected (Education P2).
 * A batch's monthly fee is a line on the family's voucher; the teacher earns
 * their % of what is paid for it, in the month the payment arrives, split in
 * proportion across the voucher's lines, after concessions or gross as the
 * school chooses, and tuition too if the school shares it. Payroll fixes it
 * on a separate Fee share line and carries later changes forward.
 *
 * The Khan family: Ali (5-A, 10% concession, in the Physics batch) and Sara
 * (6). November: Ali tuition 3,000 - 300, Sara 3,500, Physics 4,000 - 400 =
 * Rs 9,800 on one voucher.
 */
class BatchesAndFeeShareTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected Employee $kamran;

    protected Employee $nadia;

    protected Batch $physics;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('academy', ['payroll_enabled' => true]);
        $this->kamran = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Sir Kamran', 'designation' => 'Teacher', 'rate' => 20000, 'joined_on' => '2026-01-01']);
        $this->nadia = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Miss Nadia', 'designation' => 'Teacher', 'rate' => 25000, 'joined_on' => '2026-01-01']);
        $physicsSubject = Subjects::save($this->shop->id, ['name' => 'Physics']);
        $this->physics = Batches::save($this->shop->id, ['name' => 'MDCAT evening', 'subject_id' => $physicsSubject->id, 'employee_id' => $this->kamran->id, 'monthly_fee' => 4000, 'share_percent' => 40, 'days' => [1, 3, 5], 'starts_at' => '16:00', 'ends_at' => '17:30']);
        $this->ali->update(['concession_percent' => 10]);
        Batches::enroll($this->physics, $this->ali, '2026-11-01');
    }

    protected function voucher(): FeeVoucher
    {
        return FeeVoucher::where('customer_id', $this->khan->id)->latest('id')->firstOrFail();
    }

    protected function share(Employee $teacher, string $month): float
    {
        return (new FeeShares)->forMonth($this->shop->id, $teacher->id, $month);
    }

    public function test_a_batch_fee_is_a_line_on_the_voucher_with_the_childs_concession_and_never_billed_twice(): void
    {
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        $line = DB::table('sale_items')->where('batch_id', $this->physics->id)->first();

        $this->assertSame('Physics · MDCAT evening · Nov 2026', $line->product_name);
        $this->assertSame(['4000.00', '400.00', $this->ali->id], [$line->unit_price, $line->discount_amount, $line->student_id]);
        $this->assertSame(9800.0, $this->voucher()->total());

        $this->assertSame(0, FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id)['issued']);
        $this->assertSame(1, DB::table('sale_items')->where('batch_id', $this->physics->id)->count());
    }

    public function test_leaving_a_batch_stops_its_fee_after_that_month_and_a_billed_batch_stays(): void
    {
        Batches::leave($this->physics, $this->ali, '2026-11-20');
        $november = FeeVouchers::preview($this->shop->id, '2026-11', null, '2026-11-01')->firstWhere('family.id', $this->khan->id);
        $december = FeeVouchers::preview($this->shop->id, '2026-12', null, '2026-12-01')->firstWhere('family.id', $this->khan->id);

        $this->assertNotNull(collect($november['lines'])->firstWhere('batch_id', $this->physics->id));
        $this->assertNull(collect($december['lines'])->firstWhere('batch_id', $this->physics->id));

        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        $this->expectException(ValidationException::class);
        Batches::remove($this->physics);
    }

    public function test_an_academy_student_can_be_in_batches_only(): void
    {
        $bilal = $this->admit('Bilal', $this->fiveA, ['name' => 'Asif', 'phone' => '03011111111'], ['class_section_id' => '']);
        $this->assertNull($bilal->class_section_id);
        Batches::enroll($this->physics, $bilal, '2026-11-01');

        $plan = FeeVouchers::preview($this->shop->id, '2026-11', null, '2026-11-01')->firstWhere('family.id', $bilal->customer_id);
        $this->assertSame([4000.0], array_column($plan['lines'], 'unit_price'));
    }

    public function test_the_teacher_earns_their_share_of_what_is_paid_in_the_month_it_is_paid(): void
    {
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        CustomerPayments::receiveAtCounter($this->khan, 4900, 'cash', null, $this->owner->id);

        // Half the voucher paid: half of Physics' 3,600 after the concession, at 40%.
        $this->assertSame(720.0, $this->share($this->kamran, '2026-11-01'));
        $this->assertSame(0.0, $this->share($this->nadia, '2026-11-01'), 'Tuition earns nothing unless the school shares it');

        // The other half arrives in December: it counts in December.
        $this->travelTo(now()->addMonth());
        CustomerPayments::receiveAtCounter($this->khan, 4900, 'cash', null, $this->owner->id);
        $this->assertSame(720.0, $this->share($this->kamran, '2026-12-01'));
        $this->assertSame(720.0, $this->share($this->kamran, '2026-11-01'));
    }

    public function test_gross_and_tuition_sharing_are_the_schools_choice(): void
    {
        Subjects::setForSection($this->fiveA, [Subjects::save($this->shop->id, ['name' => 'English'])->id => ['employee_id' => $this->nadia->id, 'share_percent' => 10]]);
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        CustomerPayments::receiveAtCounter($this->khan, 4900, 'cash', null, $this->owner->id);

        $this->shop->update(['fee_share_basis' => FeeShareBasis::Gross]);
        $this->assertSame(800.0, $this->share($this->kamran, '2026-11-01'), 'Half of the full 4,000, at 40%');

        $this->shop->update(['fee_share_basis' => FeeShareBasis::AfterConcessions, 'fee_share_scope' => FeeShareScope::BatchesAndTuition]);
        // Half of Ali's tuition after concession (2,700) at Nadia's 10% for English in 5-A; Sara's class has no shares.
        $this->assertSame(135.0, $this->share($this->nadia, '2026-11-01'));
        $this->assertSame(720.0, $this->share($this->kamran, '2026-11-01'));

        Livewire::test('batches.index')->set('tab', 'share')->set('month', '2026-11')->assertSee('Sir Kamran')->assertSee('Rs 720.00')->assertSee('Rs 135.00');
    }

    public function test_payroll_puts_the_share_on_its_own_line_and_carries_a_later_change_forward(): void
    {
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        CustomerPayments::receiveAtCounter($this->khan, 4900, 'cash', null, $this->owner->id);

        Payroll::generate($this->shop->id, '2026-11', null, $this->owner->id);
        $slip = Payslip::where('employee_id', $this->kamran->id)->firstOrFail();
        $this->assertSame('720.00', (string) $slip->lines()->where('label', 'Fee share Nov 2026')->value('amount'));
        $this->assertSame(0, $slip->lines()->where('label', 'like', 'Commission%')->count());
        $this->assertSame(0, Payslip::where('employee_id', $this->nadia->id)->firstOrFail()->lines()->where('label', 'like', 'Fee share%')->count());
        Payroll::pay($slip->fresh(), '2026-12-01', null, $this->owner->id);

        // After payday, Rs 980 of November's payment turns out not to have arrived (a tenth of the voucher).
        SalePayment::create(['shop_id' => $this->shop->id, 'sale_id' => $this->voucher()->sale_id, 'amount' => -980, 'payment_date' => '2026-11-20', 'payment_method' => 'cash']);
        $this->travelTo(now()->addMonth());
        CustomerPayments::receiveAtCounter($this->khan, 4900, 'cash', null, $this->owner->id);

        Payroll::generate($this->shop->id, '2026-12', null, $this->owner->id);
        $december = Payslip::where('employee_id', $this->kamran->id)->whereDate('period', '2026-12-01')->firstOrFail();
        $line = $december->lines()->where('label', 'like', 'Fee share%')->firstOrFail();
        $this->assertSame('576.00', (string) $line->amount, '720 for December less the 144 paid on the November money that never came');
        $this->assertStringContainsString('Rs 144.00 from earlier months', $line->label);

        Payroll::cancel($december->fresh(), $this->owner->id, 'redo');
        $this->assertSame(1, FeeShareLock::where('employee_id', $this->kamran->id)->count());
    }

    public function test_other_businesses_payroll_is_untouched(): void
    {
        $retail = Shop::create(['name' => 'Corner Shop', 'business_category' => 'kiryana', 'payroll_enabled' => true]);
        Employee::create(['shop_id' => $retail->id, 'name' => 'Salesman', 'rate' => 15000, 'joined_on' => '2026-01-01']);

        Payroll::generate($retail->id, '2026-11', null, null);
        $this->assertSame(0, FeeShareLock::where('shop_id', $retail->id)->count());
        $this->assertSame([], (new FeeShares)->lines($retail->id, '2026-11-01', '2026-11-30')->all());
    }

    public function test_a_teachers_batches_cant_clash(): void
    {
        $this->expectExceptionMessage('Sir Kamran already teaches the MDCAT evening batch');
        Batches::save($this->shop->id, ['name' => 'FSc Physics', 'employee_id' => $this->kamran->id, 'monthly_fee' => 3000, 'days' => [3], 'starts_at' => '17:00', 'ends_at' => '18:00']);
    }
}
