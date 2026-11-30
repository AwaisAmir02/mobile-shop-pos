<?php

namespace App\Ledger\Builders;

use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Models\StockIn;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * A bakery production run (Food group P1). The ingredients' value moves from
 * their batches into the finished batch inside Inventory, so nothing posts,
 * except the paisa that rounding the run's cost into a per-unit cost leaves
 * between the two (to Inventory Adjustments), so the ledger keeps matching
 * the batches exactly.
 */
class ProductionRunBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->isCancelled()) {
            return [];
        }

        $batch = StockIn::withoutGlobalScopes()->where('production_run_id', $document->id)->first();

        if ($batch === null) {
            return [];
        }

        $difference = round(Quantity::money($batch->cost_price ?? 0, $batch->quantity) - (float) $document->total_cost, 2);

        if ($difference == 0.0) {
            return [];
        }

        return $difference > 0
            ? [Line::debit(Chart::INVENTORY, $difference, $document->made_on, $batch->branch_id), Line::credit(Chart::ADJUSTMENTS, $difference, $document->made_on, $batch->branch_id)]
            : [Line::debit(Chart::ADJUSTMENTS, -$difference, $document->made_on, $batch->branch_id), Line::credit(Chart::INVENTORY, -$difference, $document->made_on, $batch->branch_id)];
    }

    public function description(Model $document): string
    {
        return 'Production #'.$document->id.($document->isCancelled() ? ' cancelled' : '');
    }
}
