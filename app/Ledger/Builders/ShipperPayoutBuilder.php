<?php

namespace App\Ledger\Builders;

use App\Enums\RecordStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use Illuminate\Database\Eloquent\Model;

/**
 * A shipper paid their COD (Courier group C3). The part kept for the charges
 * leaves "COD Owed to Shippers" with the bill's own payment (SaleBuilder);
 * here goes the rest: the money paid out, and the tax held until it is paid
 * over.
 */
class ShipperPayoutBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->status === RecordStatus::Cancelled) {
            return [];
        }

        $date = $document->payout_date;

        return [
            Line::debit(Chart::COD_OWED, round((float) $document->net_amount + (float) $document->tax_withheld, 2), $date, null, 'customer', $document->customer_id),
            Line::credit(Chart::paidThrough($document->payment_method, $document->shop_account_id), $document->net_amount, $date),
            Line::credit(Chart::WITHHOLDINGS, $document->tax_withheld, $date),
        ];
    }

    public function description(Model $document): string
    {
        return 'Shipper payout '.$document->number().($document->status === RecordStatus::Cancelled ? ' (cancelled)' : '');
    }
}
