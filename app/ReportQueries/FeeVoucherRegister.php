<?php

namespace App\ReportQueries;

use App\Enums\SaleLineKind;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\FeeVoucher;
use App\Models\SaleItem;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Fee vouchers for one month (the Fee Vouchers screen), kept apart from the
 * Sales list: who was billed, what is paid and what is still owed, overall
 * and class by class.
 *
 * Class-wise figures: a family voucher can bill children in several classes
 * but is paid as one bill, so what was paid on it is shared between its
 * children's lines in proportion to their amounts.
 *
 * $sectionIds limits it to families with a child in those sections
 * (App\Support\ClassScope); null is the whole school.
 */
class FeeVoucherRegister
{
    public function __construct(
        private readonly int $shopId,
        private readonly string $period,
        private readonly ?array $sectionIds = null,
    ) {}

    /**
     * @param  string  $status  '' (standing), paid, unpaid, overdue, cancelled
     * @return Collection<int, FeeVoucher> with sale (payment sums), family, and studentNames
     */
    public function vouchers(string $status = '', ?int $classId = null, string $search = ''): Collection
    {
        $today = now('Asia/Karachi')->toDateString();

        $vouchers = $this->query()
            ->when($classId !== null, fn (Builder $q) => $q->whereIn('fee_vouchers.sale_id', $this->saleIdsForClass($classId)))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->whereHas('family', fn ($f) => $f->withoutGlobalScopes()->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%'))
                ->orWhereIn('fee_vouchers.customer_id', Student::withoutGlobalScopes()->where('shop_id', $this->shopId)->where(fn ($s) => $s->where('name', 'like', '%'.$search.'%')->orWhere('admission_no', $search))->select('customer_id'))
                ->orWhere('fee_vouchers.challan_no', $search)
                ->orWhere('fee_vouchers.id', (int) ltrim(preg_replace('/\D/', '', $search), '0') ?: -1)))
            ->orderBy('fee_vouchers.id')
            ->get();

        $names = $this->studentNames($vouchers->pluck('sale_id')->all());

        return $vouchers
            ->each(fn (FeeVoucher $v) => $v->setAttribute('student_names', $names[$v->sale_id] ?? ''))
            ->filter(fn (FeeVoucher $v) => match ($status) {
                'cancelled' => $v->isCancelled(),
                'paid' => ! $v->isCancelled() && $v->amountDue() <= 0,
                'unpaid' => ! $v->isCancelled() && $v->amountDue() > 0,
                'overdue' => ! $v->isCancelled() && $v->amountDue() > 0 && $v->due_on->toDateString() < $today,
                default => ! $v->isCancelled(),
            })
            ->values();
    }

    /** @return array{count: int, billed: float, collected: float, outstanding: float} standing vouchers only */
    public function summary(): array
    {
        $standing = $this->query()->get()->reject(fn (FeeVoucher $v) => $v->isCancelled());

        return [
            'count' => $standing->count(),
            'billed' => round($standing->sum(fn (FeeVoucher $v) => $v->total()), 2),
            'collected' => round($standing->sum(fn (FeeVoucher $v) => $v->paid()), 2),
            'outstanding' => round($standing->sum(fn (FeeVoucher $v) => $v->amountDue()), 2),
        ];
    }

    /**
     * Class by class for the month: students billed, billed, collected and outstanding.
     *
     * @return Collection<int, array{class: string, students: int, billed: float, collected: float, outstanding: float}>
     */
    public function byClass(): Collection
    {
        $vouchers = $this->query()->get()->reject(fn (FeeVoucher $v) => $v->isCancelled())->keyBy('sale_id');

        if ($vouchers->isEmpty()) {
            return collect();
        }

        $lines = SaleItem::withoutGlobalScopes()->whereIn('sale_id', $vouchers->keys())->where('line_kind', SaleLineKind::Fee->value)->get();
        $students = Student::withoutGlobalScopes()->with('section.schoolClass')->whereIn('id', $lines->pluck('student_id')->filter()->unique())->get()->keyBy('id');
        $rows = [];

        foreach ($lines as $line) {
            $voucher = $vouchers->get($line->sale_id);
            $class = $students->get($line->student_id)?->section?->schoolClass;
            $key = $class?->id ?? 0;
            // The voucher's discount and payments, shared by its lines' amounts.
            $share = $voucher->sale->subtotal > 0 ? (float) $line->line_total / (float) $voucher->sale->subtotal : 0.0;
            $billed = $share * $voucher->total();
            $paidShare = $voucher->total() > 0 ? $billed * $voucher->paid() / $voucher->total() : 0.0;

            $rows[$key] ??= ['class' => $class?->name ?? 'Family charges', 'sort' => $class?->sort_order ?? PHP_INT_MAX, 'students' => [], 'billed' => 0.0, 'collected' => 0.0];
            $rows[$key]['billed'] += $billed;
            $rows[$key]['collected'] += $paidShare;

            if ($line->student_id !== null) {
                $rows[$key]['students'][$line->student_id] = true;
            }
        }

        return collect($rows)->sortBy('sort')->values()->map(fn (array $row) => [
            'class' => $row['class'],
            'students' => count($row['students']),
            'billed' => round($row['billed'], 2),
            'collected' => round($row['collected'], 2),
            'outstanding' => round($row['billed'] - $row['collected'], 2),
        ]);
    }

    /** @return array<int, string> sale id => "Ali, Sara" (the children on it) */
    public function studentNames(array $saleIds): array
    {
        if ($saleIds === []) {
            return [];
        }

        $lines = SaleItem::withoutGlobalScopes()->whereIn('sale_id', $saleIds)->whereNotNull('student_id')->get(['sale_id', 'student_id']);
        $names = Student::withoutGlobalScopes()->whereIn('id', $lines->pluck('student_id')->unique())->pluck('name', 'id');

        return $lines->groupBy('sale_id')->map(fn ($rows) => $rows->pluck('student_id')->unique()->map(fn ($id) => $names[$id] ?? '')->filter()->implode(', '))->all();
    }

    protected function query(): Builder
    {
        return FeeVoucher::withoutGlobalScopes()
            ->with(['sale' => fn ($q) => $q->withoutGlobalScopes()->withSum('payments', 'amount')->withSum('returns', 'due_reduction'), 'family' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('fee_vouchers.shop_id', $this->shopId)
            ->whereDate('fee_vouchers.period', substr($this->period, 0, 7).'-01')
            ->when($this->sectionIds !== null, fn (Builder $q) => $q->whereIn('fee_vouchers.customer_id', Student::withoutGlobalScopes()->whereIn('class_section_id', $this->sectionIds)->where('status', StudentStatus::Active->value)->select('customer_id')));
    }

    protected function saleIdsForClass(int $classId): \Illuminate\Database\Query\Builder
    {
        return SaleItem::withoutGlobalScopes()->getQuery()
            ->select('sale_id')
            ->whereIn('student_id', Student::withoutGlobalScopes()->whereIn('class_section_id', ClassSection::withoutGlobalScopes()->where('school_class_id', $classId)->select('id'))->select('id'));
    }
}
