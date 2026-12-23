<?php

namespace App\Actions;

use App\Enums\EducationTool;
use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Enums\LibraryCopyStatus;
use App\Enums\LibraryLoanStatus;
use App\Enums\StudentStatus;
use App\Models\Customer;
use App\Models\FeeCharge;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Models\Shop;
use App\Models\Student;
use App\Support\BatchExpiry;
use App\Support\LibraryRules;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lending library copies to students (EducationTool::Library): issue, renew,
 * take back, or mark lost, under the owner's rules (LibraryRules).
 *
 * Money goes the way every school fine goes, never a second way: a late
 * fine fixed when the book comes back, or a lost book's charge, is a pending
 * FeeCharge for the child's family (FeeVouchers::addCharge), billed on their
 * next fee voucher and collected with it. A fine still waiting may be waived
 * (the charge is cancelled); once it is on a voucher it is changed the
 * voucher's way (a concession). Without fee vouchers on the plan nothing is
 * charged: the late days are still kept on the loan.
 */
class LibraryLoans
{
    public static function issue(Shop $shop, int $studentId, LibraryCopy $copy, ?int $userId, ?string $dueOn = null): LibraryLoan
    {
        $rules = LibraryRules::for($shop);
        $today = BatchExpiry::today();
        $due = filled($dueOn) ? self::date($dueOn, 'dueOn') : CarbonImmutable::parse($today)->addDays($rules->loanDays)->toDateString();

        if ($due < $today) {
            throw ValidationException::withMessages(['dueOn' => 'The due date can\'t be before today.']);
        }

        return DB::transaction(function () use ($shop, $studentId, $copy, $userId, $rules, $today, $due) {
            $student = Student::withoutGlobalScopes()->where('shop_id', $shop->id)->whereKey($studentId)->lockForUpdate()->first();

            if ($student === null || $student->status !== StudentStatus::Active) {
                throw ValidationException::withMessages(['studentId' => 'Choose a student who is studying here now.']);
            }

            $copy = LibraryCopy::withoutGlobalScopes()->where('shop_id', $shop->id)->whereKey($copy->id)->lockForUpdate()->firstOrFail();

            if ($copy->status !== LibraryCopyStatus::Available) {
                throw ValidationException::withMessages(['copy' => $copy->reference().' is '.mb_strtolower($copy->status->label()).', not on the shelf.']);
            }

            $out = LibraryLoan::withoutGlobalScopes()->where('student_id', $student->id)->where('status', LibraryLoanStatus::Issued->value)->count();

            if ($rules->maxBooks > 0 && $out >= $rules->maxBooks) {
                throw ValidationException::withMessages(['studentId' => $student->name.' already has '.$out.' '.str('book')->plural($out).' out, the most a student may have.']);
            }

            $loan = new LibraryLoan([
                'library_copy_id' => $copy->id,
                'library_book_id' => $copy->library_book_id,
                'student_id' => $student->id,
                'issued_on' => $today,
                'due_on' => $due,
                'issued_by' => $userId,
            ]);
            $loan->shop_id = $shop->id;
            $loan->save();
            $copy->update(['status' => LibraryCopyStatus::Issued]);

            return $loan;
        });
    }

    /** Another loan period from today, while it isn't late and renewals are left. */
    public static function renew(LibraryLoan $loan): LibraryLoan
    {
        return DB::transaction(function () use ($loan) {
            $loan = self::lockOut($loan);
            $rules = LibraryRules::for(Shop::findOrFail($loan->shop_id));
            $today = BatchExpiry::today();

            if ($loan->isOverdue($today)) {
                throw ValidationException::withMessages(['loan' => 'It is late, so it can\'t be renewed. Take it back (with any fine), then issue it again.']);
            }

            if ($loan->renewals >= $rules->maxRenewals) {
                throw ValidationException::withMessages(['loan' => $rules->maxRenewals === 0
                    ? 'Your rules don\'t allow renewals.'
                    : 'It has been renewed '.$loan->renewals.' '.str('time')->plural($loan->renewals).', the most allowed.']);
            }

            $loan->update(['due_on' => CarbonImmutable::parse($today)->addDays($rules->loanDays)->toDateString(), 'renewals' => $loan->renewals + 1]);

            return $loan;
        });
    }

    /**
     * Back on the shelf. The late days are worked out to the day it came back
     * and the fine by the rules; $fine overrides it (less, or 0 to let it go),
     * never more than the rules give.
     */
    public static function takeBack(LibraryLoan $loan, ?int $userId, ?string $returnedOn = null, ?float $fine = null): LibraryLoan
    {
        return DB::transaction(function () use ($loan, $userId, $returnedOn, $fine) {
            $loan = self::lockOut($loan);
            $shop = Shop::findOrFail($loan->shop_id);
            $on = filled($returnedOn) ? self::date($returnedOn, 'returnedOn') : BatchExpiry::today();

            if ($on < $loan->issued_on->toDateString() || $on > BatchExpiry::today()) {
                throw ValidationException::withMessages(['returnedOn' => 'It came back between the day it was issued and today.']);
            }

            $late = LibraryRules::lateDays($loan->due_on->toDateString(), $on);
            $due = self::chargesFines($shop) ? LibraryRules::for($shop)->fineFor($late) : 0.0;

            if ($fine !== null && ($fine < 0 || round($fine, 2) > $due)) {
                throw ValidationException::withMessages(['fine' => 'The fine can be from Rs 0 to Rs '.LibraryRules::rupees($due).'.']);
            }

            $charged = round($fine ?? $due, 2);
            $chargeId = $charged > 0 ? self::charge($loan, FeeChargeKind::Fine, $charged, 'Library fine: '.self::title($loan).', '.$late.' '.str('day')->plural($late).' late', $userId) : null;

            $loan->update(['status' => LibraryLoanStatus::Returned, 'returned_on' => $on, 'returned_by' => $userId, 'late_days' => $late, 'fine_amount' => $charged, 'fine_charge_id' => $chargeId]);
            LibraryCopy::withoutGlobalScopes()->whereKey($loan->library_copy_id)->update(['status' => LibraryCopyStatus::Available->value]);

            return $loan;
        });
    }

    /** Never coming back: the copy is lost, and the family is charged $charge (the book's price by default; 0 charges nothing). */
    public static function markLost(LibraryLoan $loan, ?int $userId, ?float $charge = null): LibraryLoan
    {
        return DB::transaction(function () use ($loan, $userId, $charge) {
            $loan = self::lockOut($loan);
            $shop = Shop::findOrFail($loan->shop_id);
            $price = round((float) ($charge ?? $loan->book()->withoutGlobalScopes()->value('replacement_price') ?? 0), 2);

            if ($price < 0) {
                throw ValidationException::withMessages(['lostCharge' => 'Enter Rs 0 or more.']);
            }

            $chargeId = $price > 0 && self::chargesFines($shop, false) ? self::charge($loan, FeeChargeKind::Charge, $price, 'Library: lost book '.self::title($loan), $userId) : null;

            $loan->update(['status' => LibraryLoanStatus::Lost, 'returned_on' => BatchExpiry::today(), 'returned_by' => $userId,
                'late_days' => LibraryRules::lateDays($loan->due_on->toDateString(), BatchExpiry::today()), 'lost_charge' => $chargeId ? $price : 0, 'lost_charge_id' => $chargeId]);
            LibraryCopy::withoutGlobalScopes()->whereKey($loan->library_copy_id)->update(['status' => LibraryCopyStatus::Lost->value]);

            return $loan;
        });
    }

    /** Lets a fine go while it is still waiting for a voucher. */
    public static function waiveFine(LibraryLoan $loan): void
    {
        DB::transaction(function () use ($loan) {
            $loan = LibraryLoan::withoutGlobalScopes()->whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $charge = $loan->fine_charge_id ? FeeCharge::withoutGlobalScopes()->find($loan->fine_charge_id) : null;

            if ($charge === null || $charge->status === FeeChargeStatus::Cancelled) {
                throw ValidationException::withMessages(['loan' => 'There is no fine on this loan.']);
            }

            FeeVouchers::cancelCharge($charge);
            $loan->update(['fine_amount' => 0]);
        });
    }

    /**
     * A student's library record: what they have out now (with the fine so
     * far), their past loans, and the fines and charges still waiting for
     * the family's voucher.
     *
     * @return array{out: Collection<int, LibraryLoan>, history: Collection<int, LibraryLoan>, waiting: float, fineSoFar: float}
     */
    public static function recordFor(Student $student, int $historyLimit = 30): array
    {
        $shop = Shop::findOrFail($student->shop_id);
        $rules = LibraryRules::for($shop);
        $fines = self::chargesFines($shop);
        $today = BatchExpiry::today();
        $loans = LibraryLoan::withoutGlobalScopes()->with(['book' => fn ($q) => $q->withoutGlobalScopes(), 'copy' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('student_id', $student->id)->orderByDesc('issued_on')->orderByDesc('id');
        $out = (clone $loans)->where('status', LibraryLoanStatus::Issued->value)->get();
        $chargeIds = LibraryLoan::withoutGlobalScopes()->where('student_id', $student->id)->get(['fine_charge_id', 'lost_charge_id'])
            ->flatMap(fn (LibraryLoan $l) => [$l->fine_charge_id, $l->lost_charge_id])->filter()->values();

        return [
            'out' => $out,
            'history' => $loans->where('status', '!=', LibraryLoanStatus::Issued->value)->limit($historyLimit)->get(),
            'waiting' => $chargeIds->isEmpty() ? 0.0 : round((float) FeeCharge::withoutGlobalScopes()->whereIn('id', $chargeIds)
                ->where('status', FeeChargeStatus::Pending->value)->sum('amount'), 2),
            'fineSoFar' => $fines ? round($out->sum(fn (LibraryLoan $l) => $rules->fineFor(LibraryRules::lateDays($l->due_on->toDateString(), $today))), 2) : 0.0,
        ];
    }

    /**
     * The books a child has out, for the parent link.
     *
     * @return Collection<int, array{title: string, due_on: CarbonInterface, late_days: int, fine: float}>
     */
    public static function outFor(Student $student): Collection
    {
        $shop = Shop::findOrFail($student->shop_id);
        $rules = LibraryRules::for($shop);
        $fines = self::chargesFines($shop);
        $today = BatchExpiry::today();

        return LibraryLoan::withoutGlobalScopes()->with(['book' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('student_id', $student->id)->where('status', LibraryLoanStatus::Issued->value)->orderBy('due_on')->get()
            ->map(function (LibraryLoan $loan) use ($rules, $fines, $today) {
                $late = LibraryRules::lateDays($loan->due_on->toDateString(), $today);

                return ['title' => (string) $loan->book?->title, 'due_on' => $loan->due_on, 'late_days' => $late, 'fine' => $fines ? $rules->fineFor($late) : 0.0];
            });
    }

    /** The fine a loan out now has built up by today (0 with fines off). */
    public static function fineSoFar(LibraryLoan $loan, LibraryRules $rules, bool $fines): float
    {
        return $fines ? $rules->fineFor(LibraryRules::lateDays($loan->due_on->toDateString(), BatchExpiry::today())) : 0.0;
    }

    /** Late fines are charged only with fines switched on and fee vouchers to put them on; a lost book's charge needs only the vouchers. */
    public static function chargesFines(Shop $shop, bool $lateFine = true): bool
    {
        return $shop->usesTool(EducationTool::Fees) && (! $lateFine || LibraryRules::for($shop)->finesEnabled);
    }

    protected static function charge(LibraryLoan $loan, FeeChargeKind $kind, float $amount, string $description, ?int $userId): int
    {
        $student = Student::withoutGlobalScopes()->findOrFail($loan->student_id);
        $family = Customer::withoutGlobalScopes()->findOrFail($student->customer_id);

        return FeeVouchers::addCharge($family, $kind, $amount, $description, $student->id, null, $userId)['charge']->id;
    }

    protected static function lockOut(LibraryLoan $loan): LibraryLoan
    {
        $locked = LibraryLoan::withoutGlobalScopes()->whereKey($loan->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isOut()) {
            throw ValidationException::withMessages(['loan' => 'This book is already '.mb_strtolower($locked->status->label()).'.']);
        }

        return $locked;
    }

    protected static function title(LibraryLoan $loan): string
    {
        $title = (string) $loan->book()->withoutGlobalScopes()->value('title');
        $number = LibraryCopy::withoutGlobalScopes()->whereKey($loan->library_copy_id)->value('accession_no');

        return mb_substr($title, 0, 70).($number ? ' (Acc. '.str_pad((string) $number, 4, '0', STR_PAD_LEFT).')' : '');
    }

    protected static function date(string $value, string $field): string
    {
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Choose a date.']);
        }
    }
}
