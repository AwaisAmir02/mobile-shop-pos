<?php

namespace App\Support;

use App\Enums\PayslipStatus;
use App\Enums\StatutoryDeduction;
use App\Models\DeductionType;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\Shop;
use Carbon\CarbonInterface;

/**
 * The tax and contributions on one payslip, as a suggestion the owner can
 * change on the draft:
 *
 * - Income tax withheld: the year's tax on the salary (config/payroll_tax.php
 *   slabs for the tax year, July to June) on what was paid earlier this tax
 *   year plus this month's pay for each month left, less what was already
 *   withheld, spread over the months left. A raise or a bonus is spread the
 *   same way. Salary only: no exemptions, allowances or other income.
 * - EOBI: the employee's share (taken from pay) and the employer's (not), on
 *   the wage the shop entered (EOBI charges it on the minimum wage, not on
 *   the salary).
 * - Social security (PESSI, SESSI...): the employer's share only, on the pay
 *   of staff earning up to the shop's ceiling.
 *
 * Each shop turns each part on and enters its own figures; nothing is
 * reported to FBR, EOBI or a social security institution.
 */
final class PayrollTax
{
    /**
     * @return array{lines: list<array{statutory: StatutoryDeduction, amount: float}>, employer_eobi: ?float, employer_social_security: ?float,
     *     working: list<string>}
     */
    public static function suggest(Payslip $payslip, float $gross): array
    {
        $shop = Shop::query()->findOrFail($payslip->shop_id);
        $employee = Employee::withoutGlobalScopes()->findOrFail($payslip->employee_id);
        $lines = [];
        $working = [];

        if ($shop->payroll_tax_enabled && $employee->withhold_income_tax && $gross > 0) {
            [$tax, $note] = self::incomeTax($payslip, $gross);
            $working[] = $note;

            if ($tax > 0) {
                $lines[] = ['statutory' => StatutoryDeduction::IncomeTax, 'amount' => $tax];
            }
        }

        $eobiBase = (float) $shop->eobi_wage_base;
        $eobiOn = $shop->eobi_enabled && $employee->eobi_covered && $eobiBase > 0;

        if ($eobiOn) {
            $lines[] = ['statutory' => StatutoryDeduction::Eobi, 'amount' => round($eobiBase * (float) $shop->eobi_employee_percent / 100)];
            $working[] = 'EOBI on Rs '.number_format($eobiBase).': '.self::percent($shop->eobi_employee_percent).' from pay, '
                .self::percent($shop->eobi_employer_percent).' from you.';
        }

        $ceiling = $shop->social_security_ceiling !== null ? (float) $shop->social_security_ceiling : null;
        $ssOn = $shop->social_security_enabled && $employee->social_security_covered && $gross > 0 && ($ceiling === null || $gross <= $ceiling);

        if ($shop->social_security_enabled && $employee->social_security_covered && ! $ssOn && $gross > 0) {
            $working[] = 'Social security: pay is above your ceiling of Rs '.number_format((float) $ceiling).', so none this month.';
        }

        return [
            'lines' => $lines,
            'employer_eobi' => $eobiOn ? round($eobiBase * (float) $shop->eobi_employer_percent / 100) : null,
            'employer_social_security' => $ssOn ? round($gross * (float) $shop->social_security_percent / 100) : null,
            'working' => $working,
        ];
    }

    /** Applies suggest() to a payslip being generated: its statutory lines, and the employer's shares. */
    public static function apply(Payslip $payslip): void
    {
        $payslip->load('lines');
        $payslip->recalculate($payslip->lines);
        $suggestion = self::suggest($payslip, $payslip->grossEarnings());

        foreach ($suggestion['lines'] as $line) {
            $type = self::type($payslip->shop_id, $line['statutory']);
            $payslip->lines()->create(['shop_id' => $payslip->shop_id, 'kind' => PayslipLine::DEDUCTION, 'label' => $type->name, 'amount' => $line['amount'],
                'deduction_type_id' => $type->id, 'reduces_cost' => false]);
        }

        self::fillEmployer($payslip, $suggestion);
    }

    /** @param  array{employer_eobi: ?float, employer_social_security: ?float, working: list<string>}  $suggestion */
    public static function fillEmployer(Payslip $payslip, array $suggestion): void
    {
        $payslip->forceFill(['employer_eobi' => $suggestion['employer_eobi'], 'employer_social_security' => $suggestion['employer_social_security'],
            'tax_working' => $suggestion['working'] ?: null]);
    }

    /** The shop's deduction type for a statutory deduction, made the first time it is needed. */
    public static function type(int $shopId, StatutoryDeduction $statutory): DeductionType
    {
        return DeductionType::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shopId, 'statutory' => $statutory->value],
            ['name' => self::freeName($shopId, $statutory->typeName()), 'reduces_cost' => false, 'is_active' => true]);
    }

    /** The tax year (July to June) a month falls in: July 2026 is in tax year 2027. */
    public static function taxYear(CarbonInterface $month): int
    {
        return $month->month >= 7 ? $month->year + 1 : $month->year;
    }

    /** The year's tax on $income by a tax year's slabs; null when the year has no table. */
    public static function annualTax(int $taxYear, float $income): ?float
    {
        $table = config('payroll_tax.income_tax.'.$taxYear);

        if ($table === null) {
            return null;
        }

        $floor = 0.0;
        $tax = 0.0;

        foreach ($table['bands'] as [$upTo, $fixed, $percent]) {
            if ($upTo === null || $income <= $upTo) {
                $tax = $fixed + max(0.0, $income - $floor) * $percent / 100;
                break;
            }

            $floor = (float) $upTo;
        }

        $surcharge = $table['surcharge'] ?? null;

        if ($surcharge !== null && $income > $surcharge['above']) {
            $tax += $tax * $surcharge['percent'] / 100;
        }

        return round($tax, 2);
    }

    /** @return array{0: float, 1: string} this month's tax and how it was worked out */
    protected static function incomeTax(Payslip $payslip, float $gross): array
    {
        $month = $payslip->period->copy()->startOfMonth();
        $year = self::taxYear($month);
        $start = $month->copy()->setDate($year - 1, 7, 1);
        $monthsLeft = (int) $month->diffInMonths($start->copy()->addYear()) ?: 1;

        $earlier = Payslip::withoutGlobalScopes()->where('employee_id', $payslip->employee_id)->whereKeyNot($payslip->id)
            ->where('status', PayslipStatus::Paid->value)->whereDate('period', '>=', $start->toDateString())->whereDate('period', '<', $month->toDateString())
            ->with('lines')->get();
        $taxTypeId = self::type($payslip->shop_id, StatutoryDeduction::IncomeTax)->id;
        $earlierGross = round((float) $earlier->sum(fn (Payslip $p) => $p->grossEarnings()), 2);
        $withheld = round((float) $earlier->flatMap->lines->where('deduction_type_id', $taxTypeId)->sum(fn (PayslipLine $l) => (float) $l->amount), 2);

        $projected = round($earlierGross + $gross * $monthsLeft, 2);
        $annual = self::annualTax($year, $projected);

        if ($annual === null) {
            return [0.0, 'No tax slabs for tax year '.$year.' yet: enter the tax yourself.'];
        }

        $tax = max(0.0, round(($annual - $withheld) / $monthsLeft));
        $note = 'Tax year '.$year.': yearly pay about Rs '.number_format($projected).', tax Rs '.number_format($annual)
            .($withheld > 0 ? ', Rs '.number_format($withheld).' already withheld' : '').', over '.$monthsLeft.' '.($monthsLeft === 1 ? 'month' : 'months').' left.';

        if ($earlier->isEmpty() && $monthsLeft < 12) {
            $note .= ' No earlier payslip this tax year is in the app: if they were paid before '.$month->format('F').', change the tax.';
        }

        return [$tax, $note];
    }

    protected static function percent(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.').'%';
    }

    /** "Income tax withheld", or with a number after it if the shop already has a type of that name. */
    protected static function freeName(int $shopId, string $name): string
    {
        $taken = DeductionType::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', 'like', $name.'%')->pluck('name')->all();

        if (! in_array($name, $taken, true)) {
            return $name;
        }

        $n = 2;

        while (in_array($name.' '.$n, $taken, true)) {
            $n++;
        }

        return $name.' '.$n;
    }
}
