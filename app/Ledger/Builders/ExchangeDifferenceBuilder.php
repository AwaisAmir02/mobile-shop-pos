<?php

namespace App\Ledger\Builders;

use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use Illuminate\Database\Eloquent\Model;

/**
 * The rupees a foreign-currency payment moved over or under what it settled
 * at the bill's booked rate (Company group P2, App\Actions\ForeignPayments).
 * The payment itself posts at the booked value with its sale or batch, so the
 * receivable or payable clears exactly; this posts the rest between the cash
 * or account and Exchange Gain/Loss.
 */
class ExchangeDifferenceBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        // Rupees moved less rupees booked, so in for a client's payment, out for a vendor's.
        $in = $document->sale_payment_id !== null ? (float) $document->amount : -(float) $document->amount;
        $through = Chart::paidThrough($document->payment_method, $document->shop_account_id);

        return [
            Line::debit($through, $in, $document->moved_on, $document->branch_id),
            Line::credit(Chart::EXCHANGE_DIFFERENCE, $in, $document->moved_on, $document->branch_id),
        ];
    }

    public function description(Model $document): string
    {
        return 'Exchange '.($document->gain() >= 0 ? 'gain' : 'loss').': '.$document->currency->format($document->foreign_amount);
    }
}
