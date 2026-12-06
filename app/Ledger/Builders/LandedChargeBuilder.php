<?php

namespace App\Ledger\Builders;

use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Models\LandedChargeAllocation;
use Illuminate\Database\Eloquent\Model;

/**
 * A landed charge (Company group P2, App\Actions\LandedCosts): duty, clearing
 * or freight paid to land an import. The share that raised stock still on
 * hand is Inventory; the share of units already sold goes to Inventory
 * Adjustments, as a vendor invoice's correction does, because those sales
 * keep the cost they were made at. Cancelled, it posts nothing: the batches
 * were put back exactly as they were.
 */
class LandedChargeBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->isCancelled()) {
            return [];
        }

        $allocations = LandedChargeAllocation::withoutGlobalScopes()->where('landed_charge_id', $document->id)->get();
        $date = $document->paid_on;
        $branch = $document->branch_id;

        return [
            Line::debit(Chart::INVENTORY, round((float) $allocations->sum('inventory_amount'), 2), $date, $branch),
            Line::debit(Chart::ADJUSTMENTS, round((float) $allocations->sum('sold_amount'), 2), $date, $branch),
            Line::credit(Chart::paidThrough($document->payment_method, $document->shop_account_id), $document->amount, $date, $branch),
        ];
    }

    public function description(Model $document): string
    {
        return 'Import charge: '.$document->description().($document->isCancelled() ? ' (cancelled)' : '');
    }
}
