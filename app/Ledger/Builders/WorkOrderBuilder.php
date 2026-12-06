<?php

namespace App\Ledger\Builders;

use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Models\FoodIngredientUse;
use Illuminate\Database\Eloquent\Model;

/**
 * A factory's work order (Company group P2): the materials issued to it left
 * Inventory for Work in Progress. Posted as one figure, everything issued and
 * not given back, re-posted as that changes; each completion's
 * ProductionRunBuilder moves the materials it claimed back into Inventory with
 * the finished batch, so Work in Progress is what the order still holds.
 * A cancelled order gave everything back, so it posts nothing.
 */
class WorkOrderBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->isCancelled()) {
            return [];
        }

        $uses = FoodIngredientUse::withoutGlobalScopes()->where('work_order_id', $document->id)->where('shortfall', false)->get();
        $issued = round($uses->sum(fn (FoodIngredientUse $use) => $use->value()), 2);

        if ($issued <= 0) {
            return [];
        }

        $date = $uses->min('used_on')?->toDateString() ?? $document->created_at->toDateString();

        return [
            Line::debit(Chart::WORK_IN_PROGRESS, $issued, $date, null),
            Line::credit(Chart::INVENTORY, $issued, $date, null),
        ];
    }

    public function description(Model $document): string
    {
        return 'Work order '.$document->reference().' materials issued';
    }
}
