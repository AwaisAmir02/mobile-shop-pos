<?php

namespace App\Ledger\Builders;

use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Models\StockIn;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * A production run (bakery or factory). The materials' value moves from
 * their batches into the finished batch inside Inventory, so that part posts
 * nothing. What does post:
 * - the conversion cost (labour and overhead per unit, Company group P1):
 *   Inventory against Production Overhead Absorbed, so the factory's own
 *   wages and overheads, booked as expenses, are offset by what went into
 *   stock;
 * - the paisa that rounding the run's cost into a per-unit cost leaves
 *   between the two (to Inventory Adjustments), so the ledger keeps
 *   matching the batches exactly.
 *
 * By-products are batches on the same run: their value came off the main
 * batch, so the difference is taken over all of the run's batches together.
 */
class ProductionRunBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        if ($document->isCancelled()) {
            return [];
        }

        $batches = StockIn::withoutGlobalScopes()->where('production_run_id', $document->id)->orderBy('is_byproduct')->orderBy('id')->get();
        $batch = $batches->firstWhere('is_byproduct', false);

        if ($batch === null) {
            return [];
        }

        $lines = [];
        $conversion = round((float) $document->conversion_cost, 2);
        $materials = round((float) $document->total_cost, 2);

        // A work order's completion: the materials it claimed come back from Work in Progress (WorkOrderBuilder).
        if ($document->work_order_id !== null && $materials > 0) {
            $lines[] = Line::debit(Chart::INVENTORY, $materials, $document->made_on, $batch->branch_id);
            $lines[] = Line::credit(Chart::WORK_IN_PROGRESS, $materials, $document->made_on, $batch->branch_id);
        }

        if ($conversion > 0) {
            $lines[] = Line::debit(Chart::INVENTORY, $conversion, $document->made_on, $batch->branch_id);
            $lines[] = Line::credit(Chart::OVERHEAD_ABSORBED, $conversion, $document->made_on, $batch->branch_id);
        }

        // A job worker's charge is posted with their batch (StockInBuilder), so it is no rounding.
        $value = round($batches->sum(fn (StockIn $made) => Quantity::money($made->cost_price ?? 0, $made->quantity)), 2);
        $difference = round($value - $materials - $conversion - round((float) $document->outside_charge, 2), 2);

        if ($difference > 0) {
            $lines[] = Line::debit(Chart::INVENTORY, $difference, $document->made_on, $batch->branch_id);
            $lines[] = Line::credit(Chart::ADJUSTMENTS, $difference, $document->made_on, $batch->branch_id);
        } elseif ($difference < 0) {
            $lines[] = Line::debit(Chart::ADJUSTMENTS, -$difference, $document->made_on, $batch->branch_id);
            $lines[] = Line::credit(Chart::INVENTORY, -$difference, $document->made_on, $batch->branch_id);
        }

        return $lines;
    }

    public function description(Model $document): string
    {
        return 'Production #'.$document->id.($document->isCancelled() ? ' cancelled' : '');
    }
}
