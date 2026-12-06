<?php

namespace App\Actions;

use App\Enums\SalePaymentMethod;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Income tax a client keeps back when it pays an invoice (Company group P1,
 * CompanyTool::ClientWithholding): a company paying Rs 100,000 sends Rs
 * 90,000 and a certificate for the Rs 10,000 it paid to the tax department
 * on the shop's behalf.
 *
 * It settles that part of the bill without money moving: a sale payment of
 * method TaxWithheld, with the certificate number in its note. The ledger
 * holds it as Tax Deducted by Customers, an asset the shop claims against
 * its own income tax (the accountant should confirm the treatment); Cash &
 * Balances never counts it. A mistake is undone by a reversal of the same
 * amount, never by editing the payment.
 *
 * Nothing here works out a withholding rate or files anything: the amount
 * is what the client's certificate says.
 */
class ClientWithholding
{
    public static function record(Sale $sale, mixed $amount, ?string $certificate, ?string $date, ?int $userId): SalePayment
    {
        if (! is_numeric($amount) || round((float) $amount, 2) <= 0) {
            throw ValidationException::withMessages(['withheldAmount' => 'Enter the tax the client kept back.']);
        }

        $amount = round((float) $amount, 2);
        $date = filled($date) ? (string) $date : BatchExpiry::today();
        $certificate = mb_substr(trim((string) $certificate), 0, 60);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today() || $date < $sale->created_at->toDateString()) {
            throw ValidationException::withMessages(['withheldOn' => 'Enter a date between the invoice and today.']);
        }

        return DB::transaction(function () use ($sale, $amount, $certificate, $date, $userId) {
            $sale = Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isCancelled()) {
                throw ValidationException::withMessages(['withheldAmount' => 'This invoice is cancelled.']);
            }

            if ($sale->customer_id === null) {
                throw ValidationException::withMessages(['withheldAmount' => 'Only a customer\'s invoice can have tax withheld on it.']);
            }

            if ($amount > round($sale->amountDue(), 2)) {
                throw ValidationException::withMessages(['withheldAmount' => 'That is more than the Rs '.number_format($sale->amountDue(), 2).' still due on this invoice.']);
            }

            return $sale->payments()->create([
                'shop_id' => $sale->shop_id,
                'user_id' => $userId,
                'amount' => $amount,
                'payment_date' => $date,
                'payment_method' => SalePaymentMethod::TaxWithheld->value,
                'shop_account_id' => null,
                'note' => $certificate !== '' ? 'Certificate '.$certificate : null,
            ]);
        });
    }

    /** Undoes a withholding recorded by mistake: a reversal of the same amount, dated today. */
    public static function reverse(SalePayment $payment, ?int $userId): void
    {
        DB::transaction(function () use ($payment, $userId) {
            $payment = SalePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->payment_method !== SalePaymentMethod::TaxWithheld || (float) $payment->amount <= 0) {
                throw ValidationException::withMessages(['withheldAmount' => 'Only tax a client withheld can be undone here.']);
            }

            if (SalePayment::where('sale_id', $payment->sale_id)->where('payment_method', SalePaymentMethod::TaxWithheld->value)->where('note', 'Reverses payment #'.$payment->id)->exists()) {
                throw ValidationException::withMessages(['withheldAmount' => 'This has already been undone.']);
            }

            SalePayment::create([
                'shop_id' => $payment->shop_id,
                'sale_id' => $payment->sale_id,
                'user_id' => $userId,
                'amount' => -(float) $payment->amount,
                'payment_date' => BatchExpiry::today(),
                'payment_method' => SalePaymentMethod::TaxWithheld->value,
                'shop_account_id' => null,
                'note' => 'Reverses payment #'.$payment->id,
            ]);
        });
    }

    /** What clients have withheld on this invoice, net of reversals. */
    public static function onSale(Sale $sale): float
    {
        return round((float) SalePayment::where('sale_id', $sale->id)->where('payment_method', SalePaymentMethod::TaxWithheld->value)->sum('amount'), 2);
    }
}
