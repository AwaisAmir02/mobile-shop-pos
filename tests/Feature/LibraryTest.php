<?php

namespace Tests\Feature;

use App\Actions\LibraryBooks;
use App\Actions\LibraryLoans;
use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Enums\LibraryCopyStatus;
use App\Enums\LibraryLoanStatus;
use App\Models\FeeCharge;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Support\LibraryRules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * The library: a catalogue with numbered copies, lending to students up to
 * the rules' limit, renewals, returns with the late fine the owner set (free
 * days, a rate per day, a cap) charged on the family's next fee voucher,
 * lost books, and the student's record on their page.
 */
class LibraryTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected LibraryBook $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
        $this->book = LibraryBooks::save(null, $this->shop, ['title' => 'Treasure Island', 'author' => 'R. L. Stevenson', 'replacement_price' => 800], 3);
    }

    protected function copy(int $n = 0): LibraryCopy
    {
        return $this->book->copies()->get()[$n];
    }

    protected function rules(array $input): LibraryRules
    {
        return LibraryRules::save($this->shop, $input + ['loan_days' => 14, 'max_books' => 2, 'max_renewals' => 1, 'fines_enabled' => false, 'grace_days' => 0]);
    }

    public function test_copies_are_numbered_in_order_across_books(): void
    {
        $second = LibraryBooks::save(null, $this->shop, ['title' => 'Oliver Twist'], 2);

        $this->assertSame([1, 2, 3], $this->book->copies()->pluck('accession_no')->all());
        $this->assertSame([4, 5], $second->copies()->pluck('accession_no')->all());
        $this->assertSame('Acc. 0004', $second->copies()->first()->reference());
        $this->assertSame($second->id, LibraryBooks::copyByNumber($this->shop->id, '0004')->library_book_id);
    }

    public function test_a_book_is_lent_until_the_due_date_within_the_students_limit(): void
    {
        $this->rules(['max_books' => 2]);
        $loan = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);

        $this->assertSame('2026-11-24', $loan->due_on->toDateString());
        $this->assertSame(LibraryCopyStatus::Issued, $this->copy(0)->status);

        try {
            LibraryLoans::issue($this->shop, $this->hamza->id, $this->copy(0), $this->owner->id);
            $this->fail('Already out');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('copy', $e->errors());
        }

        LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(1), $this->owner->id);
        $this->expectException(ValidationException::class);
        LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(2), $this->owner->id);
    }

    public function test_a_late_return_is_fined_after_the_free_days_up_to_the_cap_on_the_next_voucher(): void
    {
        $rules = $this->rules(['fines_enabled' => true, 'grace_days' => 2, 'fine_per_day' => 10, 'fine_cap' => 100]);
        $this->assertSame([0.0, 0.0, 10.0, 50.0, 100.0], array_map(fn ($days) => $rules->fineFor($days), [0, 2, 3, 7, 30]));

        $loan = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);
        Carbon::setTestNow('2026-11-29 08:00:00');
        $back = LibraryLoans::takeBack($loan, $this->owner->id);

        $this->assertSame(5, $back->late_days);
        $this->assertSame('30.00', (string) $back->fine_amount);
        $charge = FeeCharge::findOrFail($back->fine_charge_id);
        $this->assertSame([FeeChargeKind::Fine, FeeChargeStatus::Pending, $this->khan->id, $this->ali->id], [$charge->kind, $charge->status, $charge->customer_id, $charge->student_id]);
        $this->assertStringContainsString('Library fine: Treasure Island (Acc. 0001), 5 days late', $charge->description);
        $this->assertSame(LibraryCopyStatus::Available, $this->copy(0)->status);

        // Lowered at the desk, never raised; a waiting fine can be let go.
        $again = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(1), $this->owner->id);
        Carbon::setTestNow('2026-12-20 08:00:00');
        try {
            LibraryLoans::takeBack($again, $this->owner->id, null, 500);
            $this->fail('Raised');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fine', $e->errors());
        }
        $lowered = LibraryLoans::takeBack($again, $this->owner->id, null, 40);
        $this->assertSame('40.00', (string) $lowered->fine_amount);
        LibraryLoans::waiveFine($lowered);
        $this->assertSame(FeeChargeStatus::Cancelled, FeeCharge::findOrFail($lowered->fine_charge_id)->status);
    }

    public function test_with_fines_off_late_days_are_kept_but_nothing_is_charged(): void
    {
        $loan = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);
        Carbon::setTestNow('2026-12-01 08:00:00');
        $back = LibraryLoans::takeBack($loan, $this->owner->id);

        $this->assertSame(7, $back->late_days);
        $this->assertNull($back->fine_charge_id);
        $this->assertSame(0, FeeCharge::count());
    }

    public function test_fines_need_a_rate_and_fee_vouchers(): void
    {
        try {
            $this->rules(['fines_enabled' => true, 'fine_per_day' => 0]);
            $this->fail('No rate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fine_per_day', $e->errors());
        }

        $this->shop->update(['business_category' => 'kiryana']);
        try {
            LibraryRules::save($this->shop->fresh(), ['loan_days' => 14, 'max_books' => 2, 'max_renewals' => 1, 'fines_enabled' => true, 'grace_days' => 0, 'fine_per_day' => 5]);
            $this->fail('No fee vouchers');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('fines_enabled', $e->errors());
        }
    }

    public function test_renewal_is_refused_when_late_or_out_of_renewals(): void
    {
        $this->rules(['max_renewals' => 1]);
        $loan = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);
        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->assertSame('2026-12-04', LibraryLoans::renew($loan)->due_on->toDateString());
        $this->expectException(ValidationException::class);
        LibraryLoans::renew($loan->fresh());
    }

    public function test_a_lost_book_charges_its_price_and_no_late_fine(): void
    {
        $this->rules(['fines_enabled' => true, 'fine_per_day' => 10]);
        $loan = LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);
        Carbon::setTestNow('2026-12-01 08:00:00');
        $lost = LibraryLoans::markLost($loan, $this->owner->id);

        $this->assertSame(LibraryLoanStatus::Lost, $lost->status);
        $this->assertSame(LibraryCopyStatus::Lost, $this->copy(0)->status);
        $this->assertSame(['800.00'], FeeCharge::pluck('amount')->map(fn ($a) => (string) $a)->all());
        $this->assertSame(FeeChargeKind::Charge, FeeCharge::first()->kind);

        $this->assertFalse(LibraryBooks::remove($this->book->fresh()), 'Lent before: put away, not deleted');
        $this->assertFalse($this->book->fresh()->is_active);
    }

    public function test_the_students_record_and_the_screens(): void
    {
        $this->rules(['fines_enabled' => true, 'fine_per_day' => 5]);
        LibraryLoans::issue($this->shop, $this->ali->id, $this->copy(0), $this->owner->id);
        Carbon::setTestNow('2026-11-26 08:00:00');

        $record = LibraryLoans::recordFor($this->ali);
        $this->assertCount(1, $record['out']);
        $this->assertSame(10.0, $record['fineSoFar']);

        $this->get(route('students.show', $this->ali))->assertOk()->assertSee('Treasure Island');
        $this->get(route('library.index'))->assertOk()->assertSee('Treasure Island');
        $this->get(route('library.books'))->assertOk()->assertSee('R. L. Stevenson');
        $this->get(route('library.rules'))->assertOk();

        Livewire::test('library.index')
            ->call('chooseStudent', $this->hamza->id)
            ->set('copyNumber', '2')
            ->call('issue')
            ->assertHasNoErrors();
        $this->assertSame($this->hamza->id, LibraryLoan::latest('id')->first()->student_id);
    }
}
