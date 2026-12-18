<?php

namespace App\Support;

use App\Actions\SaleReturns;
use App\Enums\EducationTool;
use App\Enums\FeeShareBasis;
use App\Enums\FeeShareScope;
use App\Enums\PayslipStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Models\Batch;
use App\Models\FeeHead;
use App\Models\FeeShareLock;
use App\Models\FeeVoucher;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SectionSubject;
use App\Models\Shop;
use App\Models\Student;
use App\Models\StudentEnrollment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * What teachers earn as a share of fees collected (Education group P2): the
 * one calculation the Batches screen and Payroll ask, worked out and never
 * stored (the StaffEarnings pattern). Different from StaffEarnings on
 * purpose: commission there is earned when a sale is billed, a fee share
 * only when the family pays.
 *
 * - Earned in the month each payment arrives (sale_payments.payment_date),
 *   so arrears paid late count in the month they are paid, and a payment
 *   reversed later comes off in the month of the reversal.
 * - A payment on a voucher is split across the voucher's lines in
 *   proportion: a line's part of a payment is the payment times the line's
 *   share of the voucher. The line's share is what it was billed after its
 *   own concession and its part of the voucher's discount (the school's
 *   "after concessions" basis), or its full fee as though no concession had
 *   been given ("gross"): shops.fee_share_basis.
 * - Which lines: a batch fee earns the batch's teacher the batch's share %.
 *   With shops.fee_share_scope "batches and tuition", a line under a head
 *   marked for teacher share (tuition) also earns each subject teacher of
 *   the child's section their share % for that subject (SectionSubject).
 *   Admission, transport, fines and anything else earn nothing.
 *
 * Payroll: generating a payslip fixes the month's share on it (FeeShareLock)
 * and adds a "Fee share" line, separate from any commission. Once that
 * payslip is paid, a later change to those months shows up as the
 * difference and is carried into the next payslip, never by editing a paid
 * one.
 */
class FeeShares
{
    /**
     * Every share-earning part of a payment in a period, for one teacher or all.
     *
     * @return Collection<int, array{payment_id: int, sale_id: int, voucher: string, date: string, employee_id: int, name: string, base: float, percent: float, share: float}>
     */
    public function lines(int $shopId, string $from, string $to, ?int $employeeId = null): Collection
    {
        $shop = Shop::find($shopId);

        // The teacher's share is sold with the Batches row: off the plan, nothing is shared.
        if ($shop === null || ! $shop->isEducation() || ! $shop->planAllowsRow(\App\Support\PlanCatalogue::toolKey(\App\Enums\EducationTool::Batches))) {
            return collect();
        }

        $payments = SalePayment::withoutGlobalScopes()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.shop_id', $shopId)
            ->where('sales.source', SaleSource::FeeVoucher->value)
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->whereBetween('sale_payments.payment_date', [Carbon::parse($from)->toDateString(), Carbon::parse($to)->toDateString()])
            ->orderBy('sale_payments.payment_date')->orderBy('sale_payments.id')
            ->get(['sale_payments.id', 'sale_payments.sale_id', 'sale_payments.amount', 'sale_payments.payment_date']);

        if ($payments->isEmpty()) {
            return collect();
        }

        $basis = $shop->fee_share_basis ?? FeeShareBasis::AfterConcessions;
        $withTuition = ($shop->fee_share_scope ?? FeeShareScope::Batches) === FeeShareScope::BatchesAndTuition;
        $saleIds = $payments->pluck('sale_id')->unique()->values();
        $sales = Sale::withoutGlobalScopes()->whereIn('id', $saleIds)->get()->keyBy('id');
        $vouchers = FeeVoucher::withoutGlobalScopes()->whereIn('sale_id', $saleIds)->get()->keyBy('sale_id');
        $items = SaleItem::withoutGlobalScopes()->whereIn('sale_id', $saleIds)->where('line_kind', SaleLineKind::Fee->value)->orderBy('id')->get()->groupBy('sale_id');
        $batches = Batch::withoutGlobalScopes()->where('shop_id', $shopId)->get()->keyBy('id');
        $tuitionHeads = $withTuition ? FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->where('teacher_share', true)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $teachersOf = $withTuition ? $this->subjectTeachers($shopId) : collect();
        $rows = collect();

        foreach ($payments as $payment) {
            $sale = $sales[$payment->sale_id];
            $saleItems = $items->get($payment->sale_id, collect());
            $total = round((float) $sale->total, 2);

            if ($saleItems->isEmpty() || $total <= 0) {
                continue;
            }

            $fraction = (float) $payment->amount / $total;
            $net = SaleReturns::rowValues($sale, $saleItems);

            foreach ($saleItems as $item) {
                $value = $basis === FeeShareBasis::Gross ? round((float) $item->unit_price * (float) $item->quantity, 2) : (float) $net[$item->id];
                $base = round($value * $fraction, 2);

                foreach ($this->earnersOf($item, $batches, $tuitionHeads, $teachersOf) as [$teacherId, $percent, $label]) {
                    if ($employeeId !== null && $teacherId !== $employeeId) {
                        continue;
                    }

                    $rows->push([
                        'payment_id' => (int) $payment->id,
                        'sale_id' => (int) $sale->id,
                        'voucher' => $vouchers->get($sale->id)?->number() ?? $sale->invoiceNumber(),
                        'date' => Carbon::parse($payment->payment_date)->toDateString(),
                        'employee_id' => $teacherId,
                        'name' => $label,
                        'base' => $base,
                        'percent' => $percent,
                        'share' => round($base * $percent / 100, 2),
                    ]);
                }
            }
        }

        return $rows->values();
    }

    /** A teacher's fee share for a month (any day in it). */
    public function forMonth(int $shopId, int $employeeId, string $month): float
    {
        $first = Carbon::parse($month)->startOfMonth();

        return round($this->lines($shopId, $first->toDateString(), $first->copy()->endOfMonth()->toDateString(), $employeeId)->sum('share'), 2);
    }

    /**
     * Each teacher's total for a period, highest first.
     *
     * @return Collection<int, array{employee_id: int, base: float, share: float, count: int}>
     */
    public function byTeacher(int $shopId, string $from, string $to): Collection
    {
        return $this->lines($shopId, $from, $to)
            ->groupBy('employee_id')
            ->map(fn (Collection $rows, $id) => ['employee_id' => (int) $id, 'base' => round($rows->sum('base'), 2), 'share' => round($rows->sum('share'), 2), 'count' => $rows->count()])
            ->sortByDesc('share')
            ->values();
    }

    /** What changed in months already paid: worked out now, less what their payslips were made with and adjustments already paid. */
    public function adjustmentDue(int $shopId, int $employeeId): float
    {
        $locks = FeeShareLock::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('employee_id', $employeeId)
            ->whereHas('payslip', fn ($q) => $q->where('status', PayslipStatus::Paid->value))
            ->get();

        $due = 0.0;

        foreach ($locks as $lock) {
            $due += $this->forMonth($shopId, $employeeId, $lock->period->toDateString()) - (float) $lock->computed - (float) $lock->adjustment;
        }

        return round($due, 2);
    }

    /**
     * Called by Payroll::generate for a school: fixes the month's share on the
     * payslip and adds the Fee share line. A negative adjustment can only take
     * the line down to nothing; the rest waits.
     */
    public static function prefill(Payslip $payslip): void
    {
        $shop = Shop::find($payslip->shop_id);

        if ($shop === null || ! $shop->usesTool(EducationTool::Fees)) {
            return;
        }

        $shares = new self;
        $computed = $shares->forMonth($payslip->shop_id, $payslip->employee_id, $payslip->period->toDateString());
        $adjustment = $shares->adjustmentDue($payslip->shop_id, $payslip->employee_id);
        $amount = round($computed + $adjustment, 2);
        $applied = $amount > 0 ? $adjustment : round(-$computed, 2);

        FeeShareLock::create(['shop_id' => $payslip->shop_id, 'employee_id' => $payslip->employee_id, 'payslip_id' => $payslip->id, 'period' => $payslip->period->toDateString(), 'computed' => $computed, 'adjustment' => $applied]);

        if ($amount > 0) {
            $label = 'Fee share '.$payslip->period->format('M Y').(round($adjustment, 2) != 0.0 ? ' (incl. '.($adjustment > 0 ? '+' : '−').'Rs '.number_format(abs($adjustment), 2).' from earlier months)' : '');
            $payslip->lines()->create(['shop_id' => $payslip->shop_id, 'kind' => PayslipLine::EARNING, 'label' => mb_substr($label, 0, 100), 'amount' => $amount, 'reduces_cost' => false]);
        }
    }

    /** Payroll::cancel: the month is open again and is fixed afresh by its next payslip. */
    public static function release(Payslip $payslip): void
    {
        FeeShareLock::withoutGlobalScopes()->where('payslip_id', $payslip->id)->delete();
    }

    /**
     * Who earns on a fee line, at what %, and what to call it.
     *
     * @return list<array{0: int, 1: float, 2: string}>
     */
    protected function earnersOf(SaleItem $item, Collection $batches, array $tuitionHeads, Collection $teachersOf): array
    {
        if ($item->batch_id !== null) {
            $batch = $batches->get($item->batch_id);

            return $batch !== null && $batch->employee_id !== null && (float) $batch->share_percent > 0
                ? [[(int) $batch->employee_id, (float) $batch->share_percent, $item->product_name]]
                : [];
        }

        if ($item->fee_head_id === null || $item->student_id === null || ! in_array((int) $item->fee_head_id, $tuitionHeads, true)) {
            return [];
        }

        $sectionId = $this->sectionFor((int) $item->student_id, $item->fee_period?->toDateString());

        return $teachersOf->get($sectionId, collect())
            ->map(fn (SectionSubject $taught) => [(int) $taught->employee_id, (float) $taught->share_percent, $item->product_name.' ('.($taught->subject?->name ?? 'subject').')'])
            ->values()
            ->all();
    }

    /** Subject teachers with a share, per section. */
    protected function subjectTeachers(int $shopId): Collection
    {
        return SectionSubject::withoutGlobalScopes()->with(['subject' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $shopId)->whereNotNull('employee_id')->where('share_percent', '>', 0)
            ->orderBy('id')->get()
            ->groupBy('class_section_id');
    }

    /** The section a child was in for the month a line bills (their enrolment then, else now). */
    protected function sectionFor(int $studentId, ?string $period): ?int
    {
        if ($period !== null) {
            $enrolment = StudentEnrollment::withoutGlobalScopes()->where('student_id', $studentId)
                ->where('from_date', '<=', Carbon::parse($period)->endOfMonth()->toDateString())
                ->where(fn ($q) => $q->whereNull('to_date')->orWhere('to_date', '>', $period))
                ->orderByDesc('from_date')->orderByDesc('id')
                ->value('class_section_id');

            if ($enrolment !== null) {
                return (int) $enrolment;
            }
        }

        $section = Student::withoutGlobalScopes()->whereKey($studentId)->value('class_section_id');

        return $section !== null ? (int) $section : null;
    }
}
