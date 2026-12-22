<?php

namespace App\Actions;

use App\Enums\RetainerStatus;
use App\Enums\SaleLineKind;
use App\Models\Customer;
use App\Models\Retainer;
use App\Models\RetainerBill;
use App\Models\RetainerExtra;
use App\Models\Sale;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly retainers that bill themselves (Company group P1,
 * CompanyTool::Retainers), the fee-voucher pattern: one invoice per month,
 * through CreateSale with one SaleLineKind::Custom line and the shop's sales
 * tax, left unpaid to be paid like any bill.
 *
 * - A month is due on its bill day (1 to 28), from the month of the start
 *   date (on or after the start date) to the end date, while the retainer
 *   is active. The daily retainers:bill run (billDue) bills every due month
 *   not billed yet, catching up any it missed since the retainer was added.
 * - A month is billed at most once (retainer_bills, unique per month). A
 *   cancelled invoice keeps its row, so the daily run never quietly bills
 *   that month again; "Bill again" (billAgain) replaces it on purpose.
 *
 * Included hours, only on a retainer that has them: hours
 * logged on it (Timesheets) count against the allowance of the calendar
 * month they were worked in (months()).
 * - Unused hours are gone at the month's end unless the retainer rolls some
 *   over: then up to rollover_hours of that month's own allowance, from a
 *   month that was billed, used first and only in the month after.
 * - Hours over the allowance are never charged by themselves. Once the month
 *   is over someone decides how many to charge and at what (decideExtra),
 *   and they go on the next invoice; or billExtras() bills them on their
 *   own when no next invoice is coming. A decided month's hours are locked.
 */
class Retainers
{
    public static function save(
        ?Retainer $retainer, int $shopId, int $customerId, string $name, mixed $amount, mixed $billDay, string $startsOn, ?string $endsOn, ?int $userId,
        ?string $currency = null, mixed $exchangeRate = null, mixed $includedHours = null, mixed $hourlyRate = null, mixed $rolloverHours = null,
    ): Retainer
    {
        // Company group P2: billed in a foreign currency, each month at the rate set here (kept up to date by the shop).
        $foreign = ForeignMoney::currency($currency);
        $rate = $foreign !== null ? ForeignMoney::rate($exchangeRate) : null;

        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shopId)->find($customerId)
            ?? throw ValidationException::withMessages(['customerId' => 'Choose the client.']);
        $name = mb_substr(trim($name), 0, 150);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Say what the retainer is for.']);
        }

        if (! is_numeric($amount) || (float) $amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter the monthly amount.']);
        }

        if (! is_numeric($billDay) || (int) $billDay < 1 || (int) $billDay > 28 || (float) $billDay != (int) $billDay) {
            throw ValidationException::withMessages(['billDay' => 'Choose a day from 1 to 28, so every month has it.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOn)) {
            throw ValidationException::withMessages(['startsOn' => 'Enter the date it starts.']);
        }

        if (filled($endsOn) && $endsOn < $startsOn) {
            throw ValidationException::withMessages(['endsOn' => 'It can\'t end before it starts.']);
        }

        $hours = self::hourTerms($includedHours, $hourlyRate, $rolloverHours);

        if ($retainer !== null && $retainer->currency !== $foreign && self::unbilledExtras($retainer)->exists()) {
            throw ValidationException::withMessages(['currency' => 'Extra hours are approved in the old currency and not billed yet. Bill or undo them first.']);
        }

        $attributes = $hours + [
            // The allowance starts with the month it is switched on.
            'hours_since' => $hours['included_hours'] !== null ? ($retainer?->hours_since ?? substr(BatchExpiry::today(), 0, 7)) : null,
            'customer_id' => $customer->id,
            'name' => $name,
            'amount' => round((float) $amount, 2),
            'bill_day' => (int) $billDay,
            'starts_on' => $startsOn,
            'ends_on' => filled($endsOn) ? $endsOn : null,
            'currency' => $foreign,
            'exchange_rate' => $rate,
        ];

        if ($retainer === null) {
            return Retainer::create($attributes + ['shop_id' => $shopId, 'status' => RetainerStatus::Active, 'user_id' => $userId]);
        }

        // Months already billed keep their invoices; only later months follow the new terms.
        $retainer->update($attributes);

        return $retainer;
    }

    /** @return array{included_hours: ?float, rollover_hours: ?float, hourly_rate: ?float} */
    protected static function hourTerms(mixed $included, mixed $rate, mixed $rollover): array
    {
        $number = fn (mixed $value) => is_numeric($value) ? round((float) $value, 2) : -1.0;

        if (blank($included)) {
            return ['included_hours' => null, 'rollover_hours' => null, 'hourly_rate' => null];
        }

        if ($number($included) <= 0 || $number($included) > 10000) {
            throw ValidationException::withMessages(['includedHours' => 'Enter the hours a month includes, or leave it blank.']);
        }

        if (filled($rate) && ($number($rate) <= 0 || $number($rate) > 99999999)) {
            throw ValidationException::withMessages(['hourlyRate' => 'Enter what an extra hour bills, or leave it blank.']);
        }

        if (filled($rollover) && ($number($rollover) <= 0 || $number($rollover) > $number($included))) {
            throw ValidationException::withMessages(['rolloverHours' => 'Enter how many unused hours can carry over, up to the hours included.']);
        }

        return ['included_hours' => $number($included), 'rollover_hours' => filled($rollover) ? $number($rollover) : null, 'hourly_rate' => filled($rate) ? $number($rate) : null];
    }

    /**
     * Each month since its hours were switched on, oldest first: the
     * allowance, what came over from the month before, the hours used, what
     * is left, what went over, and what was decided about that.
     *
     * @return array<string, array{period: string, included: float, carried: float, used: float, left: float, over: float, finished: bool, extra: ?RetainerExtra}>
     */
    public static function months(Retainer $retainer, ?string $today = null): array
    {
        if ($retainer->included_hours === null || $retainer->hours_since === null) {
            return [];
        }

        $today ??= BatchExpiry::today();
        $current = substr($today, 0, 7);
        $endsOn = $retainer->ends_on?->toDateString();
        $closed = $retainer->status === RetainerStatus::Ended || ($endsOn !== null && $endsOn < $today);
        $last = $endsOn !== null ? min($current, substr($endsOn, 0, 7)) : $current;
        $bills = RetainerBill::withoutGlobalScopes()->with('sale')->where('retainer_id', $retainer->id)->get()->keyBy('period');
        $extras = RetainerExtra::withoutGlobalScopes()->with('sale')->where('retainer_id', $retainer->id)->get()->keyBy('period');
        $used = Timesheet::withoutGlobalScopes()->where('retainer_id', $retainer->id)->selectRaw("DATE_FORMAT(worked_on, '%Y-%m') as period, SUM(hours) as total")->groupBy('period')->toBase()->pluck('total', 'period');
        $months = [];
        $carried = 0.0;

        for ($month = CarbonImmutable::parse(max($retainer->hours_since, $retainer->starts_on->format('Y-m')).'-01'); $month->format('Y-m') <= $last; $month = $month->addMonthNoOverflow()) {
            $period = $month->format('Y-m');
            $bill = $bills->get($period);
            // A month already billed keeps the terms it was billed on.
            $terms = $bill?->included_hours !== null ? $bill : $retainer;
            $included = (float) $terms->included_hours;
            $worked = round((float) ($used[$period] ?? 0), 2);

            $months[$period] = [
                'period' => $period,
                'included' => $included,
                'carried' => $carried,
                'used' => $worked,
                'left' => max(0.0, round($included + $carried - $worked, 2)),
                'over' => max(0.0, round($worked - $included - $carried, 2)),
                'finished' => $closed || $period < $current,
                'extra' => $extras->get($period),
            ];

            // What came over is used first and goes no further; only a month that was billed passes its own unused hours on.
            $unused = max(0.0, $included - max(0.0, $worked - $carried));
            $carried = $bill?->sale !== null && ! $bill->sale->isCancelled() ? round(min($unused, (float) $terms->rollover_hours), 2) : 0.0;
        }

        return $months;
    }

    /**
     * Decides a finished month's hours over the allowance: how many to
     * charge and at what, or 0 to let them go.
     */
    public static function decideExtra(Retainer $retainer, string $period, mixed $hours, mixed $rate, ?int $userId): RetainerExtra
    {
        return DB::transaction(function () use ($retainer, $period, $hours, $rate, $userId) {
            $retainer = Retainer::withoutGlobalScopes()->whereKey($retainer->id)->lockForUpdate()->firstOrFail();
            $month = self::months($retainer)[$period] ?? null;

            if ($month === null || $month['over'] <= 0 || $month['extra'] !== null) {
                throw ValidationException::withMessages(['extraHours' => 'There are no hours waiting for a decision in that month.']);
            }

            if (! $month['finished']) {
                throw ValidationException::withMessages(['extraHours' => 'That month isn\'t over yet.']);
            }

            if (! is_numeric($hours) || round((float) $hours, 2) < 0 || round((float) $hours, 2) > $month['over']) {
                throw ValidationException::withMessages(['extraHours' => 'Enter the hours to charge, up to '.Timesheets::format($month['over']).'.']);
            }

            $hours = round((float) $hours, 2);

            if ($hours > 0 && (! is_numeric($rate) || round((float) $rate, 2) <= 0 || (float) $rate > 99999999)) {
                throw ValidationException::withMessages(['extraRate' => 'Enter what an extra hour bills.']);
            }

            return RetainerExtra::create([
                'shop_id' => $retainer->shop_id, 'retainer_id' => $retainer->id, 'period' => $period, 'over_hours' => $month['over'],
                'hours' => $hours, 'rate' => $hours > 0 ? round((float) $rate, 2) : null, 'user_id' => $userId,
            ]);
        });
    }

    /** Takes a decision back, while it isn't on an invoice. */
    public static function undoExtra(RetainerExtra $extra): void
    {
        DB::transaction(function () use ($extra) {
            $extra = RetainerExtra::withoutGlobalScopes()->whereKey($extra->id)->lockForUpdate()->firstOrFail();

            if ($extra->sale_id !== null) {
                throw ValidationException::withMessages(['retainer' => 'These hours are on an invoice. Cancel it first.']);
            }

            $extra->delete();
        });
    }

    /** @return Builder<RetainerExtra> hours approved to charge and on no invoice yet */
    public static function unbilledExtras(Retainer $retainer): Builder
    {
        return RetainerExtra::withoutGlobalScopes()->where('retainer_id', $retainer->id)->whereNull('sale_id')->where('hours', '>', 0)->orderBy('period');
    }

    /** Whether another monthly invoice is coming, for approved hours to go on. */
    public static function hasNextBill(Retainer $retainer): bool
    {
        if (! $retainer->isActive()) {
            return false;
        }

        if ($retainer->ends_on === null || self::duePeriods($retainer) !== []) {
            return true;
        }

        $today = CarbonImmutable::parse(BatchExpiry::today());
        $next = $today->setDay($retainer->bill_day);

        return ($next->gt($today) ? $next : $next->addMonthNoOverflow())->toDateString() <= $retainer->ends_on->toDateString();
    }

    /** Bills approved hours on an invoice of their own, when no monthly invoice is coming for them. */
    public static function billExtras(Retainer $retainer, ?int $userId): Sale
    {
        return DB::transaction(function () use ($retainer, $userId) {
            $retainer = Retainer::withoutGlobalScopes()->whereKey($retainer->id)->lockForUpdate()->firstOrFail();

            if (self::hasNextBill($retainer)) {
                throw ValidationException::withMessages(['retainer' => 'These hours go on the next monthly invoice.']);
            }

            $extras = self::unbilledExtras($retainer)->lockForUpdate()->get();

            if ($extras->isEmpty()) {
                throw ValidationException::withMessages(['retainer' => 'No approved hours are waiting to be billed.']);
            }

            return self::invoice($retainer, [], $extras, BatchExpiry::today(), $userId);
        });
    }

    /** Its invoice was cancelled: the extra hours on it wait for the next one. */
    public static function billCancelled(Sale $sale): void
    {
        RetainerExtra::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
    }

    /** Refuses a change to the hours of a month already decided (or before one), and dates the retainer doesn't cover. */
    public static function assertHoursOpen(int $retainerId, string $workedOn, string $key = 'workedOn'): void
    {
        $retainer = Retainer::withoutGlobalScopes()->whereKey($retainerId)->lockForUpdate()->firstOrFail();

        // Taking hours out is fine whatever the dates are now.
        if ($key === 'workedOn' && ($workedOn < $retainer->starts_on->toDateString() || ($retainer->ends_on !== null && $workedOn > $retainer->ends_on->toDateString()))) {
            throw ValidationException::withMessages([$key => 'The retainer doesn\'t cover that day.']);
        }

        $decided = RetainerExtra::withoutGlobalScopes()->where('retainer_id', $retainerId)->max('period');

        if ($decided !== null && substr($workedOn, 0, 7) <= $decided) {
            throw ValidationException::withMessages([$key => 'The extra hours of '.CarbonImmutable::parse($decided.'-01')->format('F Y').' are already decided, so hours up to then stay as they are. Undo that on Retainers first.']);
        }
    }

    /** What it has made: its invoices less the hours and expenses on it, worked out as for a project (Projects::profitOf). */
    public static function profit(Retainer $retainer): array
    {
        return Projects::profitOf('retainer_id', $retainer->id, RetainerBill::withoutGlobalScopes()->where('retainer_id', $retainer->id)->pluck('sale_id')
            ->concat(RetainerExtra::withoutGlobalScopes()->where('retainer_id', $retainer->id)->pluck('sale_id')));
    }

    public static function setStatus(Retainer $retainer, RetainerStatus $status): void
    {
        if ($retainer->status === RetainerStatus::Ended) {
            throw ValidationException::withMessages(['status' => 'An ended retainer stays ended. Add a new one to start again.']);
        }

        $retainer->update(['status' => $status]);
    }

    /**
     * The months due on $today and not billed yet ("2026-12"), oldest first.
     *
     * @return list<string>
     */
    public static function duePeriods(Retainer $retainer, ?string $today = null): array
    {
        if (! $retainer->isActive()) {
            return [];
        }

        $today ??= BatchExpiry::today();
        $billed = RetainerBill::withoutGlobalScopes()->where('retainer_id', $retainer->id)->pluck('period')->all();
        // From the month it starts in, or the month it was added in if that is later: no billing years back.
        $from = CarbonImmutable::parse(max($retainer->starts_on->toDateString(), $retainer->created_at?->toDateString() ?? $retainer->starts_on->toDateString()))->startOfMonth();
        $periods = [];

        for ($month = $from; $month->toDateString() <= $today; $month = $month->addMonthNoOverflow()) {
            $billOn = $month->setDay($retainer->bill_day)->toDateString();

            if ($billOn > $today || $billOn < $retainer->starts_on->toDateString() || ($retainer->ends_on !== null && $billOn > $retainer->ends_on->toDateString())) {
                continue;
            }

            if (! in_array($month->format('Y-m'), $billed, true)) {
                $periods[] = $month->format('Y-m');
            }
        }

        return $periods;
    }

    /**
     * Bills every month due across all shops (the daily retainers:bill run).
     *
     * @return int invoices made
     */
    public static function billDue(?string $today = null): int
    {
        $made = 0;

        $shops = [];

        Retainer::withoutGlobalScopes()->where('status', RetainerStatus::Active->value)->orderBy('id')->each(function (Retainer $retainer) use ($today, &$made, &$shops) {
            // A shop whose plan stopped selling retainers bills none by itself (they wait, unbilled, for the row to return).
            $shops[$retainer->shop_id] ??= (bool) \App\Models\Shop::find($retainer->shop_id)?->usesTool(\App\Enums\CompanyTool::Retainers);

            if (! $shops[$retainer->shop_id]) {
                return;
            }

            foreach (self::duePeriods($retainer, $today) as $period) {
                self::billPeriod($retainer, $period, null);
                $made++;
            }
        });

        return $made;
    }

    /** Bills one month now, if it is due and not billed ("Bill now" on the screen). */
    public static function billNow(Retainer $retainer, ?int $userId): ?Sale
    {
        $period = self::duePeriods($retainer)[0] ?? null;

        return $period !== null ? self::billPeriod($retainer, $period, $userId) : null;
    }

    /** Bills a month again after its invoice was cancelled. */
    public static function billAgain(RetainerBill $bill, ?int $userId): Sale
    {
        $sale = $bill->sale_id !== null ? Sale::withoutGlobalScopes()->find($bill->sale_id) : null;

        if ($sale !== null && ! $sale->isCancelled()) {
            throw ValidationException::withMessages(['retainer' => 'This month\'s invoice is still standing. Cancel it first to bill the month again.']);
        }

        return self::billPeriod(Retainer::withoutGlobalScopes()->findOrFail($bill->retainer_id), $bill->period, $userId, replacing: true);
    }

    protected static function billPeriod(Retainer $retainer, string $period, ?int $userId, bool $replacing = false): Sale
    {
        return DB::transaction(function () use ($retainer, $period, $userId, $replacing) {
            $retainer = Retainer::withoutGlobalScopes()->whereKey($retainer->id)->lockForUpdate()->firstOrFail();
            $bill = RetainerBill::withoutGlobalScopes()->where('retainer_id', $retainer->id)->where('period', $period)->lockForUpdate()->first();

            if ($bill !== null && ! $replacing) {
                throw ValidationException::withMessages(['retainer' => 'That month has already been billed.']);
            }

            $month = CarbonImmutable::createFromFormat('Y-m-d', $period.'-01');
            $billOn = min($month->setDay($retainer->bill_day)->toDateString(), BatchExpiry::today());

            // The extra hours approved since the last invoice go on this one.
            $sale = self::invoice($retainer, [[$retainer->name.' - '.$month->format('M Y'), (float) $retainer->amount]], self::unbilledExtras($retainer)->lockForUpdate()->get(), $billOn, $userId);
            $billed = ['sale_id' => $sale->id, 'included_hours' => $retainer->included_hours, 'rollover_hours' => $retainer->rollover_hours];

            if ($bill === null) {
                RetainerBill::create($billed + ['shop_id' => $retainer->shop_id, 'retainer_id' => $retainer->id, 'period' => $period]);
            } else {
                $bill->update($billed);
            }

            return $sale;
        });
    }

    /**
     * One unpaid invoice: the lines given, then a line for each month's extra hours, which are marked as on it.
     *
     * @param  list<array{0: string, 1: float}>  $lines  name and amount in the retainer's currency
     * @param  Collection<int, RetainerExtra>  $extras
     */
    protected static function invoice(Retainer $retainer, array $lines, Collection $extras, string $date, ?int $userId): Sale
    {
        foreach ($extras as $extra) {
            $lines[] = [$retainer->name.' - '.Timesheets::format($extra->hours).' extra hours in '.CarbonImmutable::parse($extra->period.'-01')->format('M Y').' at '.$retainer->money($extra->rate), $extra->amount()];
        }

        $sale = CreateSale::handle(
            lines: [],
            invoiceDiscount: 0.0,
            customerId: $retainer->customer_id,
            userId: $userId,
            saleDate: $date,
            amountPaid: 0.0,
            shopId: $retainer->shop_id,
            services: array_map(fn (array $line) => [
                'kind' => SaleLineKind::Custom->value,
                'name' => mb_substr($line[0], 0, 255),
                'unit_price' => $retainer->currency !== null ? ForeignMoney::toRupees($line[1], $retainer->exchange_rate) : $line[1],
                'quantity' => 1,
            ], $lines),
            salesTax: $retainer->currency === null,
        );

        if ($retainer->currency !== null) {
            ForeignPayments::bookBill($sale, $retainer->currency, (float) $retainer->exchange_rate, round(array_sum(array_column($lines, 1)), 2));
        }

        RetainerExtra::withoutGlobalScopes()->whereIn('id', $extras->pluck('id'))->update(['sale_id' => $sale->id]);

        return $sale;
    }
}
