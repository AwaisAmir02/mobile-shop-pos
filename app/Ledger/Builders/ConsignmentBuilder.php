<?php

namespace App\Ledger\Builders;

use App\Enums\ConsignmentStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use Illuminate\Database\Eloquent\Model;

/**
 * A courier's delivered COD parcel (Courier group C3): cash collected for the
 * shipper, not handed in yet, and owed to them from that moment. Its charge
 * is a bill of its own (SaleBuilder). Any other parcel posts nothing.
 */
class ConsignmentBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->status !== ConsignmentStatus::Delivered || (float) $document->cod_amount <= 0 || $document->customer_id === null) {
            return [];
        }

        return [
            Line::debit(Chart::COD_TO_HAND_IN, $document->cod_amount, $document->deliveredOn()),
            Line::credit(Chart::COD_OWED, $document->cod_amount, $document->deliveredOn(), null, 'customer', $document->customer_id),
        ];
    }

    public function description(Model $document): string
    {
        return 'COD on parcel '.$document->tracking_number;
    }
}
