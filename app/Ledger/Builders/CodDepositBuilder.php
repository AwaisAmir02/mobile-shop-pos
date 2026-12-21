<?php

namespace App\Ledger\Builders;

use App\Enums\RecordStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use Illuminate\Database\Eloquent\Model;

/** COD handed in, in full: a shortage is taken back out by the advance against the rider (EmployeeAdvanceBuilder), so the account moves by what was counted. */
class CodDepositBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->status === RecordStatus::Cancelled) {
            return [];
        }

        return [
            Line::debit(Chart::paidThrough($document->payment_method, $document->shop_account_id), $document->expected, $document->deposit_date),
            Line::credit(Chart::COD_TO_HAND_IN, $document->expected, $document->deposit_date),
        ];
    }

    public function description(Model $document): string
    {
        return 'COD deposit '.$document->number().($document->status === RecordStatus::Cancelled ? ' (cancelled)' : '');
    }
}
