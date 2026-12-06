<?php

namespace App\Actions;

use App\Enums\SalePaymentMethod;
use App\Enums\StockInPaymentSource;
use App\Models\ExchangeDifference;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockIn;
use App\Support\ForeignMoney;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A payment in a foreign currency (Company group P2), the one way both sides
 * work: a foreign bill (a foreign purchase order's batches, an export bill)
 * was booked in rupees at its rate. A payment of so many dollars settles that
 * many dollars of it at the booked rate, through the ordinary payment rows
 * (RecordStockInPayment, a sale payment), so what is owed and every screen
 * reading it are unchanged; the rupees that really moved at the day's rate
 * differ by the exchange gain or loss, kept beside the payment as an
 * ExchangeDifference with its own ledger entry and Cash & Balances line.
 */
class ForeignPayments
{
    /**
     * Pays a foreign purchase order's unpaid batches, oldest first.
     *
     * @return list<ExchangeDifference>
     */
    public static function payVendor(PurchaseOrder $order, mixed $foreignAmount, mixed $rate, string $paidFrom, ?int $userId): array
    {
        $currency = $order->currency ?? throw ValidationException::withMessages(['foreignAmount' => 'This order is in rupees: pay it from Stock In History as usual.']);
        $rate = ForeignMoney::rate($rate, 'paymentRate');
        $foreign = self::amount($foreignAmount);
        [$method, $accountId] = LandedCosts::paidFrom($order->shop_id, $paidFrom);

        return DB::transaction(function () use ($order, $currency, $rate, $foreign, $method, $accountId, $userId) {
            // One payment on the order at a time: each batch is locked again as it is paid.
            PurchaseOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->first();
            $batches = self::unpaidBatches($order);
            $owed = round($batches->sum(fn (StockIn $batch) => self::foreignOwed($batch)), 2);

            if ($foreign > $owed) {
                throw ValidationException::withMessages(['foreignAmount' => 'Only '.$currency->format($owed).' is owed on what has been received on this order.']);
            }

            $left = $foreign;
            $differences = [];

            foreach ($batches as $batch) {
                if ($left <= 0) {
                    break;
                }

                $batchOwed = self::foreignOwed($batch);
                $take = round(min($left, $batchOwed), 2);
                // Settling all of it clears it exactly, whatever the rounding.
                $booked = $take === $batchOwed ? $batch->amountOwed() : min($batch->amountOwed(), ForeignMoney::toRupees($take, $batch->exchange_rate));
                $moved = ForeignMoney::toRupees($take, $rate);
                $note = $currency->format($take).' at '.self::rateText($rate);

                RecordStockInPayment::add($batch, $booked, $userId, StockInPaymentSource::Payment, null, $method, $accountId, $note);
                $payment = $batch->payments()->latest('id')->first();

                $differences[] = ExchangeDifference::create([
                    'shop_id' => $batch->shop_id,
                    'branch_id' => $batch->branch_id,
                    'stock_in_payment_id' => $payment->id,
                    'currency' => $currency,
                    'foreign_amount' => $take,
                    'booked_rate' => $batch->exchange_rate,
                    'paid_rate' => $rate,
                    'amount' => round($moved - $booked, 2),
                    'payment_method' => $method,
                    'shop_account_id' => $accountId,
                    'moved_on' => $payment->payment_date,
                ]);

                $left = round($left - $take, 2);
            }

            return $differences;
        });
    }

    /** A client paying a foreign bill in its currency. */
    public static function receive(Sale $sale, mixed $foreignAmount, mixed $rate, ?string $paymentMethod, ?int $shopAccountId, ?int $userId): ExchangeDifference
    {
        $currency = $sale->currency ?? throw ValidationException::withMessages(['foreignAmount' => 'This bill is in rupees.']);
        $rate = ForeignMoney::rate($rate, 'paymentRate');
        $foreign = self::amount($foreignAmount);

        return DB::transaction(function () use ($sale, $currency, $rate, $foreign, $paymentMethod, $shopAccountId, $userId) {
            $sale = Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isCancelled()) {
                throw ValidationException::withMessages(['foreignAmount' => 'This bill is cancelled.']);
            }

            $due = $sale->amountDue();
            $foreignDue = self::foreignDue($sale);

            if ($foreign > $foreignDue) {
                throw ValidationException::withMessages(['foreignAmount' => 'Only '.$currency->format($foreignDue).' is due on this bill.']);
            }

            $booked = $foreign === $foreignDue ? $due : min($due, ForeignMoney::toRupees($foreign, $sale->exchange_rate));
            $moved = ForeignMoney::toRupees($foreign, $rate);
            $attributes = SalePaymentMethod::paymentAttributes($paymentMethod, $shopAccountId, $sale->shop_id, $booked);

            if ($attributes['payment_method'] === null) {
                throw ValidationException::withMessages(['paymentMethod' => 'Choose where the money came in.']);
            }

            /** @var SalePayment $payment */
            $payment = $sale->payments()->create(array_merge([
                'user_id' => $userId,
                'amount' => $booked,
                'payment_date' => now()->toDateString(),
                'note' => $currency->format($foreign).' at '.self::rateText($rate),
            ], $attributes));

            return ExchangeDifference::create([
                'shop_id' => $sale->shop_id,
                'branch_id' => $sale->branch_id,
                'sale_payment_id' => $payment->id,
                'currency' => $currency,
                'foreign_amount' => $foreign,
                'booked_rate' => $sale->exchange_rate,
                'paid_rate' => $rate,
                'amount' => round($moved - $booked, 2),
                'payment_method' => $attributes['payment_method'],
                'shop_account_id' => $attributes['shop_account_id'],
                'moved_on' => $payment->payment_date,
            ]);
        });
    }

    /**
     * A bill made out in a foreign currency (an agency's milestone or retainer):
     * already saved in rupees at $rate; this records the currency beside it.
     */
    public static function bookBill(Sale $sale, \App\Enums\Currency $currency, float $rate, float $foreignTotal): Sale
    {
        $sale->update(['currency' => $currency, 'exchange_rate' => $rate, 'foreign_total' => round($foreignTotal, 2)]);

        return $sale;
    }

    /** @return Collection<int, StockIn> a foreign order's batches still owed, oldest first */
    public static function unpaidBatches(PurchaseOrder $order): Collection
    {
        return StockIn::withoutGlobalScopes()
            ->where('shop_id', $order->shop_id)
            ->whereNotNull('currency')
            ->where('status', '!=', 'cancelled')
            ->whereIn('grn_line_id', DB::table('grn_lines')->join('grns', 'grns.id', '=', 'grn_lines.grn_id')->where('grns.purchase_order_id', $order->id)->select('grn_lines.id'))
            ->orderBy('stock_date')->orderBy('id')
            ->get()
            ->filter(fn (StockIn $batch) => $batch->amountOwed() > 0)
            ->values();
    }

    /** What is still owed on the order, in its currency. */
    public static function owedOnOrder(PurchaseOrder $order): float
    {
        return round(self::unpaidBatches($order)->sum(fn (StockIn $batch) => self::foreignOwed($batch)), 2);
    }

    /** The part of a foreign batch still owed, in its currency. */
    public static function foreignOwed(StockIn $batch): float
    {
        $total = (float) $batch->total_cost;

        return $total > 0 ? round((float) $batch->foreign_total * $batch->amountOwed() / $total, 2) : 0.0;
    }

    /** The part of a foreign bill still due, in its currency. */
    public static function foreignDue(Sale $sale): float
    {
        $total = (float) $sale->total;

        return $total > 0 ? round((float) $sale->foreign_total * $sale->amountDue() / $total, 2) : 0.0;
    }

    /** What a foreign bill's payments gained (+) or lost (-) to the rate. */
    public static function gainOnSale(Sale $sale): float
    {
        return round((float) ExchangeDifference::withoutGlobalScopes()->whereIn('sale_payment_id', $sale->payments()->select('id'))->sum('amount'), 2);
    }

    protected static function amount(mixed $amount): float
    {
        if (! is_numeric($amount) || round((float) $amount, 2) <= 0 || (float) $amount > 999999999) {
            throw ValidationException::withMessages(['foreignAmount' => 'Enter the amount paid, in the currency.']);
        }

        return round((float) $amount, 2);
    }

    protected static function rateText(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
    }
}
