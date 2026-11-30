<?php

namespace App\Support;

use App\Enums\FoodTool;
use App\Enums\PayslipStatus;
use App\Enums\SaleStatus;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\TipLock;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Tips (Food group P1): what customers left on food bills for the waiter or
 * staff member who took the order (sales.tip_amount, sales.tip_employee_id),
 * worked out and never stored, the StaffEarnings / FeeShares pattern.
 *
 * - A tip is money the shop holds for that person (Tips Owed to Staff in the
 *   ledger), not the shop's income. It is earned in the month of its bill; a
 *   bill cancelled later stops counting.
 * - It is paid out on their payslip, on a "Tips" line of its own, never
 *   pooled. Generating the payslip fixes the month's tips on it (TipLock);
 *   once that payslip is paid, a later change to those months shows up as the
 *   difference and is carried into the next payslip, never by editing a paid
 *   one. A negative difference can only take the line down to nothing.
 */
class Tips
{
    /**
     * @return Collection<int, array{sale_id: int, invoice: string, date: string, employee_id: int, amount: float}>
     */
    public function lines(int $shopId, string $from, string $to, ?int $employeeId = null): Collection
    {
        return Sale::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('status', '!=', SaleStatus::Cancelled->value)
            ->where('tip_amount', '>', 0)
            ->whereNotNull('tip_employee_id')
            ->when($employeeId !== null, fn ($q) => $q->where('tip_employee_id', $employeeId))
            ->whereBetween('created_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()])
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->map(fn (Sale $sale) => [
                'sale_id' => (int) $sale->id,
                'invoice' => $sale->invoiceNumber(),
                'date' => $sale->created_at->toDateString(),
                'employee_id' => (int) $sale->tip_employee_id,
                'amount' => round((float) $sale->tip_amount, 2),
            ])
            ->values();
    }

    public function forMonth(int $shopId, int $employeeId, string $month): float
    {
        $first = Carbon::parse($month)->startOfMonth();

        return round($this->lines($shopId, $first->toDateString(), $first->copy()->endOfMonth()->toDateString(), $employeeId)->sum('amount'), 2);
    }

    /**
     * Each person's tips for a period, highest first.
     *
     * @return Collection<int, array{employee_id: int, amount: float, count: int}>
     */
    public function byEmployee(int $shopId, string $from, string $to): Collection
    {
        return $this->lines($shopId, $from, $to)
            ->groupBy('employee_id')
            ->map(fn (Collection $rows, $id) => ['employee_id' => (int) $id, 'amount' => round($rows->sum('amount'), 2), 'count' => $rows->count()])
            ->sortByDesc('amount')
            ->values();
    }

    /** What changed in months already paid: worked out now, less what their payslips were made with and adjustments already paid. */
    public function adjustmentDue(int $shopId, int $employeeId): float
    {
        $due = 0.0;

        foreach (TipLock::withoutGlobalScopes()->where('shop_id', $shopId)->where('employee_id', $employeeId)->whereHas('payslip', fn ($q) => $q->where('status', PayslipStatus::Paid->value))->get() as $lock) {
            $due += $this->forMonth($shopId, $employeeId, $lock->period->toDateString()) - (float) $lock->computed - (float) $lock->adjustment;
        }

        return round($due, 2);
    }

    /** Called by Payroll::generate for a food business: fixes the month's tips on the payslip and adds the Tips line. */
    public static function prefill(Payslip $payslip): void
    {
        $shop = Shop::find($payslip->shop_id);

        if ($shop === null || ! $shop->usesTool(FoodTool::Orders)) {
            return;
        }

        $tips = new self;
        $computed = $tips->forMonth($payslip->shop_id, $payslip->employee_id, $payslip->period->toDateString());
        $adjustment = $tips->adjustmentDue($payslip->shop_id, $payslip->employee_id);

        if ($computed == 0.0 && $adjustment == 0.0) {
            return;
        }

        $amount = round($computed + $adjustment, 2);
        $applied = $amount > 0 ? $adjustment : round(-$computed, 2);

        TipLock::create(['shop_id' => $payslip->shop_id, 'employee_id' => $payslip->employee_id, 'payslip_id' => $payslip->id, 'period' => $payslip->period->toDateString(), 'computed' => $computed, 'adjustment' => $applied]);

        if ($amount > 0) {
            $label = 'Tips '.$payslip->period->format('M Y').(round($adjustment, 2) != 0.0 ? ' (incl. '.($adjustment > 0 ? '+' : '−').'Rs '.number_format(abs($adjustment), 2).' from earlier months)' : '');
            $payslip->lines()->create(['shop_id' => $payslip->shop_id, 'kind' => PayslipLine::EARNING, 'label' => mb_substr($label, 0, 100), 'amount' => $amount, 'reduces_cost' => false]);
            // Paid out of what the shop holds for staff, not a salary cost (PayslipBuilder).
            $payslip->forceFill(['tips_paid' => $amount])->saveQuietly();
        }
    }

    /** Payroll::cancel: the month is open again and is fixed afresh by its next payslip. */
    public static function release(Payslip $payslip): void
    {
        TipLock::withoutGlobalScopes()->where('payslip_id', $payslip->id)->delete();
    }
}
