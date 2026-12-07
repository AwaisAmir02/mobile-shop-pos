<?php

namespace App\Ledger\Builders;

use App\Enums\StockTransferStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use App\Models\StockTransferSlice;
use Illuminate\Database\Eloquent\Model;

/**
 * Stock moved between branches (Round B, B2; decision Q6). Sending moves its
 * value, at each batch's cost, out of the sending branch's Inventory into Stock
 * in transit; receiving moves what arrived into the receiving branch's
 * Inventory, and what didn't is written off. The shop's stock value doesn't
 * change, only where it sits. A draft posts nothing; a cancelled transfer
 * gave its stock back, so it posts nothing either and its earlier posting is
 * reversed. The transit lines carry no branch: on its way it is at neither.
 */
class StockTransferBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        /** @var StockTransfer $document */
        if (! in_array($document->status, [StockTransferStatus::Sent, StockTransferStatus::Received], true)) {
            return [];
        }

        // Sees every row whoever is posting: a posting must not depend on who's looking.
        $slices = StockTransferSlice::withoutGlobalScopes()
            ->whereIn('stock_transfer_line_id', StockTransferLine::withoutGlobalScopes()->where('stock_transfer_id', $document->id)->select('id'))
            ->get();
        $value = round($slices->sum(fn (StockTransferSlice $slice) => $slice->value()), 2);

        if ($value == 0.0) {
            return [];
        }

        $sentOn = $document->sent_on->toDateString();
        $lines = [
            Line::debit(Chart::STOCK_IN_TRANSIT, $value, $sentOn, null),
            Line::credit(Chart::INVENTORY, $value, $sentOn, $document->from_branch_id),
        ];

        if ($document->status === StockTransferStatus::Received) {
            $receivedOn = $document->received_on->toDateString();
            $arrived = round($slices->sum(fn (StockTransferSlice $slice) => $slice->receivedValue()), 2);
            $short = round($value - $arrived, 2);

            if ($arrived != 0.0) {
                $lines[] = Line::debit(Chart::INVENTORY, $arrived, $receivedOn, $document->to_branch_id);
            }

            if ($short != 0.0) {
                $lines[] = Line::debit(Chart::WRITE_OFFS, $short, $receivedOn, $document->to_branch_id);
            }

            $lines[] = Line::credit(Chart::STOCK_IN_TRANSIT, $value, $receivedOn, null);
        }

        return $lines;
    }

    public function description(Model $document): string
    {
        /** @var StockTransfer $document */
        $document->loadMissing(['fromBranch', 'toBranch']);

        return 'Stock transfer '.$document->reference().': '.$document->fromBranch?->name.' to '.$document->toBranch?->name;
    }
}
