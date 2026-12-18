<?php

namespace App\Actions;

use App\Enums\RetainerStatus;
use App\Enums\SaleLineKind;
use App\Models\Customer;
use App\Models\Retainer;
use App\Models\RetainerBill;
use App\Models\Sale;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use Carbon\CarbonImmutable;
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
 */
class Retainers
{
    public static function save(?Retainer $retainer, int $shopId, int $customerId, string $name, mixed $amount, mixed $billDay, string $startsOn, ?string $endsOn, ?int $userId, ?string $currency = null, mixed $exchangeRate = null): Retainer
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

        $attributes = [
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

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0.0,
                customerId: $retainer->customer_id,
                userId: $userId,
                saleDate: $billOn,
                amountPaid: 0.0,
                shopId: $retainer->shop_id,
                services: [['kind' => SaleLineKind::Custom->value, 'name' => mb_substr($retainer->name.' - '.$month->format('M Y'), 0, 255), 'unit_price' => $retainer->currency !== null ? ForeignMoney::toRupees($retainer->amount, $retainer->exchange_rate) : (float) $retainer->amount, 'quantity' => 1]],
                salesTax: $retainer->currency === null,
            );

            if ($retainer->currency !== null) {
                ForeignPayments::bookBill($sale, $retainer->currency, (float) $retainer->exchange_rate, (float) $retainer->amount);
            }

            if ($bill === null) {
                RetainerBill::create(['shop_id' => $retainer->shop_id, 'retainer_id' => $retainer->id, 'period' => $period, 'sale_id' => $sale->id]);
            } else {
                $bill->update(['sale_id' => $sale->id]);
            }

            return $sale;
        });
    }
}
