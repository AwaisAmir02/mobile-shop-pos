<?php

namespace App\Ledger\Builders;

use App\Enums\RemittanceStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Model;

/** A branch's cash on its way to head office (Courier Network N1): out of the branch's drawer the day it leaves, into head office's the day it is counted, and in transit between. */
class CodRemittanceBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->status === RemittanceStatus::Cancelled) {
            return [];
        }

        $amount = $document->movedAmount();
        $lines = [
            Line::debit(Chart::CASH_IN_TRANSIT, $amount, $document->sent_on),
            Line::credit(Chart::CASH, $amount, $document->sent_on, $document->branch_id),
        ];

        if ($document->status === RemittanceStatus::Received) {
            $lines[] = Line::debit(Chart::paidThrough($document->payment_method, $document->shop_account_id), $amount, $document->received_on, CourierNetwork::headOfficeId($document->shop_id));
            $lines[] = Line::credit(Chart::CASH_IN_TRANSIT, $amount, $document->received_on);
        }

        return $lines;
    }

    public function description(Model $document): string
    {
        return 'Cash to head office '.$document->number().($document->status === RemittanceStatus::Cancelled ? ' (cancelled)' : '');
    }
}
