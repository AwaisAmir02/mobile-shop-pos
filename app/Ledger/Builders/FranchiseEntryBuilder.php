<?php

namespace App\Ledger\Builders;

use App\Enums\FranchiseEntryType;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Model;

/**
 * A franchise's share or a correction to its account (Courier Network N2): a
 * cost and a debt from the day it is earned (owner, 2026-12-21). A minus
 * correction takes both back down. A payment posts from its expense
 * (ExpenseBuilder), which settles the debt; posting it here too would count
 * it twice. At head office's branch, which is where it is paid from.
 */
class FranchiseEntryBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->isCancelled() || $document->type === FranchiseEntryType::Payment) {
            return [];
        }

        $branchId = CourierNetwork::headOfficeId($document->shop_id);

        return [
            Line::debit(Chart::FRANCHISE_SHARES, $document->amount, $document->entry_date, $branchId),
            Line::credit(Chart::FRANCHISE_OWED, $document->amount, $document->entry_date, $branchId),
        ];
    }

    public function description(Model $document): string
    {
        return 'Franchise '.mb_strtolower($document->type->label()).', '.$document->franchise?->branch?->name.($document->consignment ? ', '.$document->consignment->tracking_number : '');
    }
}
