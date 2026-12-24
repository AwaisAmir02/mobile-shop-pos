<?php

namespace App\Actions;

use App\Enums\CourseStatus;
use App\Enums\FeeChargeKind;
use App\Enums\FeeFrequency;
use App\Enums\SaleLineKind;
use App\Enums\SaleStatus;
use App\Models\ClassFee;
use App\Models\CourseRegistration;
use App\Models\Customer;
use App\Models\FeeHead;
use App\Models\FeeVoucher;
use App\Models\SaleItem;
use App\Models\Semester;
use App\Models\Student;
use App\Models\StudentFee;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Semester fees for a college class taught in semesters. A fee head charged
 * "Each semester" goes on the semester's own voucher, one per family like a
 * monthly one (FeeVouchers::issueFor with the semester), so paying, dues,
 * reminders, fines and the parent's link all work unchanged. A head marked
 * per credit hour charges its class amount (or the student's own amount) for
 * every credit hour the student is registered for that semester.
 *
 * Only students registered for at least one course that semester are
 * billed, and each head once per student per semester. When courses change
 * after the voucher is issued: an unpaid voucher is reissued with the new
 * credit hours; once money is on it, added credit hours become a charge on
 * the family's next voucher. Dropped courses are never refunded by
 * themselves: the college gives a concession if it refunds.
 */
class SemesterFees
{
    /**
     * @param  list<int>|null  $sectionIds
     * @return Collection<int, array> what FeeVouchers::compose gives per family
     */
    public static function preview(Semester $semester, ?array $sectionIds, string $issuedOn): Collection
    {
        return self::families($semester, $sectionIds)
            ->map(fn (Customer $family) => FeeVouchers::compose($family, self::month($semester), $issuedOn, $semester))
            ->filter()
            ->values();
    }

    /**
     * @param  list<int>|null  $sectionIds
     * @return array{issued: int, total: float}
     */
    public static function generate(Semester $semester, ?array $sectionIds, string $issuedOn, string $dueOn, ?int $userId): array
    {
        if (CarbonImmutable::parse($dueOn)->lt(CarbonImmutable::parse($issuedOn)->startOfDay())) {
            throw ValidationException::withMessages(['dueOn' => 'The due date can\'t be before the issue date.']);
        }

        $issued = 0;
        $total = 0.0;

        foreach (self::families($semester, $sectionIds) as $family) {
            $voucher = FeeVouchers::issueFor($family, self::month($semester), $issuedOn, $dueOn, $userId, null, $semester);

            if ($voucher !== null) {
                $issued++;
                $total += $voucher->total();
            }
        }

        return ['issued' => $issued, 'total' => round($total, 2)];
    }

    /**
     * The semester's fee lines for a family's children registered in it.
     *
     * @param  Collection<int, Student>  $students
     * @return list<array>
     */
    public static function lines(Customer $family, Collection $students, Semester $semester, string $period): array
    {
        $students = $students->filter(fn (Student $s) => (bool) $s->section?->schoolClass?->inSemesters())->values();
        $credits = self::credits($semester, $students->pluck('id')->all());
        $students = $students->filter(fn (Student $s) => isset($credits[$s->id]))->values();

        if ($students->isEmpty()) {
            return [];
        }

        $heads = self::heads($family->shop_id);
        $classFees = ClassFee::withoutGlobalScopes()->whereIn('school_class_id', $students->map(fn ($s) => $s->section->school_class_id)->unique())
            ->get()->groupBy('school_class_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $overrides = StudentFee::withoutGlobalScopes()->whereIn('student_id', $students->pluck('id'))->get()
            ->groupBy('student_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $billed = self::alreadyBilled($semester, $students->pluck('id')->all());
        $lines = [];

        foreach ($students as $student) {
            foreach ($heads as $head) {
                if (isset($billed[$student->id.':'.$head->id])) {
                    continue;
                }

                $own = $overrides->get($student->id)?->get($head->id);
                $rate = round((float) ($own ?? $classFees->get($student->section->school_class_id)?->get($head->id) ?? 0), 2);
                $hours = $credits[$student->id];
                $amount = $head->per_credit_hour ? round($rate * $hours, 2) : $rate;

                if ($amount <= 0) {
                    continue;
                }

                $name = $head->name.($head->per_credit_hour ? ' · '.self::hoursLabel($hours) : '').' · '.$semester->name;
                $discount = $own === null && $head->concession_applies ? FeeLines::concession($student, $amount) : 0.0;
                $lines[] = FeeLines::line($name, $amount, $discount, $student->id, $head->id, $period);
            }
        }

        return $lines;
    }

    /**
     * Called after a student's courses change. Reissues their unpaid
     * semester voucher; on one with money paid, bills added credit hours as a
     * charge on the next voucher.
     */
    public static function coursesChanged(Semester $semester, Student $student, float $added, float $removed, ?int $userId): void
    {
        if ($added <= 0 && $removed <= 0) {
            return;
        }

        $vouchers = FeeVoucher::withoutGlobalScopes()->with('sale')
            ->where('semester_id', $semester->id)->where('customer_id', $student->customer_id)
            ->whereHas('sale', fn ($q) => $q->withoutGlobalScopes()->where('status', '!=', SaleStatus::Cancelled->value))
            ->orderByDesc('id')->get();
        $mine = $vouchers->first(fn (FeeVoucher $v) => self::bills($v, $student));

        // Not billed yet: an unpaid voucher of the family's takes them in; otherwise the next Issue bills them in full.
        $voucher = $mine ?? $vouchers->first(fn (FeeVoucher $v) => FeeVouchers::canReissue($v));

        if ($voucher === null) {
            return;
        }

        if (FeeVouchers::canReissue($voucher)) {
            FeeVouchers::reissue($voucher, $userId);

            return;
        }

        if ($added <= 0) {
            return;
        }

        $student->loadMissing('section');
        $own = StudentFee::withoutGlobalScopes()->where('student_id', $student->id)->pluck('amount', 'fee_head_id');
        $classFees = ClassFee::withoutGlobalScopes()->where('school_class_id', $student->section?->school_class_id)->pluck('amount', 'fee_head_id');
        $family = Customer::withoutGlobalScopes()->findOrFail($student->customer_id);

        foreach (self::heads($student->shop_id)->where('per_credit_hour', true) as $head) {
            $amount = round((float) ($own->get($head->id) ?? $classFees->get($head->id) ?? 0) * $added, 2);

            if ($amount > 0) {
                $description = $head->name.' · '.self::hoursLabel($added).' added · '.$semester->name;
                FeeVouchers::addCharge($family, FeeChargeKind::Charge, $amount, $description, $student->id, null, $userId);
            }
        }
    }

    /** "18 credit hrs", "1.5 credit hrs". */
    public static function hoursLabel(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 1), '0'), '.').' credit '.($hours == 1.0 ? 'hr' : 'hrs');
    }

    /** The month a semester's voucher is filed under: the one it starts in. */
    public static function month(Semester $semester): CarbonImmutable
    {
        return CarbonImmutable::parse($semester->starts_on)->startOfMonth();
    }

    /** @return Collection<int, FeeHead> */
    public static function heads(int $shopId): Collection
    {
        return FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)
            ->where('frequency', FeeFrequency::PerSemester->value)->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return Collection<int, Customer> families with a child registered in the semester */
    protected static function families(Semester $semester, ?array $sectionIds): Collection
    {
        $ids = CourseRegistrations::students($semester->shop_id)
            ->when($sectionIds !== null, fn ($q) => $q->whereIn('class_section_id', $sectionIds))
            ->whereHas('courseRegistrations', fn ($q) => $q->where('semester_id', $semester->id)->where('status', CourseStatus::Registered->value))
            ->distinct()->pluck('customer_id');

        return Customer::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get();
    }

    /** @return array<int, float> student id => registered credit hours (not withdrawn) */
    protected static function credits(Semester $semester, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
            ->whereIn('student_id', $studentIds)->where('status', CourseStatus::Registered->value)
            ->groupBy('student_id')->selectRaw('student_id, SUM(credit_hours) as hours')
            ->pluck('hours', 'student_id')->map(fn ($h) => round((float) $h, 1))->filter(fn ($h) => $h > 0)->all();
    }

    /** @return array<string, true> "studentId:headId" already on a standing voucher for the semester */
    protected static function alreadyBilled(Semester $semester, array $studentIds): array
    {
        return SaleItem::withoutGlobalScopes()
            ->join('fee_vouchers', 'fee_vouchers.sale_id', '=', 'sale_items.sale_id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('fee_vouchers.semester_id', $semester->id)
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->where('sale_items.line_kind', SaleLineKind::Fee->value)
            ->whereIn('sale_items.student_id', $studentIds)
            ->whereNotNull('sale_items.fee_head_id')
            ->get(['sale_items.student_id', 'sale_items.fee_head_id'])
            ->mapWithKeys(fn ($row) => [$row->student_id.':'.$row->fee_head_id => true])
            ->all();
    }

    /** Whether the voucher bills this student's semester fees. */
    protected static function bills(FeeVoucher $voucher, Student $student): bool
    {
        return SaleItem::withoutGlobalScopes()->where('sale_id', $voucher->sale_id)->where('student_id', $student->id)
            ->where('line_kind', SaleLineKind::Fee->value)->whereNotNull('fee_head_id')->exists();
    }
}
