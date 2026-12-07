<?php

namespace App\Ledger\Builders;

use App\Enums\RecordStatus;
use App\Enums\SaleStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use App\Ledger\PostsOnChangeDate;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockIn;
use App\Models\StockWriteOff;
use App\Models\StockWriteOffItem;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * Stock no batch covers: typed on the product form, quick-create or an import,
 * and sold through ConsumeStockFifo's fallback. Without this those sales would
 * credit Inventory that nothing debited. Its total value ever brought in is what
 * it's worth now at the product's cost, plus what's already left at the cost it
 * left with. Both sides move together, so only a real correction posts.
 *
 * Round B: that stock now sits in each branch's opening batch (OpeningStock),
 * which has no cost of its own. It is the same stock, so it is counted here
 * exactly as before: in the opening batch, or left from one, is "uncovered".
 * Turning stock no batch covered into an opening batch posts nothing.
 */
class ProductStockBuilder implements EntryBuilder, PostsOnChangeDate
{
    public function lines(Model $document): array
    {
        $inBatches = StockIn::withoutGlobalScopes()
            ->where('product_id', $document->id)
            ->where('status', '!=', RecordStatus::Cancelled->value)
            ->costed()
            ->pluck('quantity_remaining');
        $uncoveredBatch = fn ($query) => $query->whereNull('stock_in_id')->orWhereIn('stock_in_id', StockIn::openingIdsFor($document->id));

        $uncovered = Quantity::subtract($document->stock_quantity ?? 0, Quantity::sum($inBatches));
        $sign = Quantity::compare($uncovered, 0) < 0 ? -1 : 1;
        $worthNow = $sign * Quantity::money($document->cost_price ?? 0, abs($uncovered));

        $sold = SaleItem::withoutGlobalScopes()
            ->where('product_id', $document->id)
            ->where($uncoveredBatch)
            ->whereIn('sale_id', Sale::withoutGlobalScopes()->where('shop_id', $document->shop_id)->where('status', '!=', SaleStatus::Cancelled->value)->select('id'))
            ->get()
            ->sum(fn (SaleItem $item) => $item->cost_price !== null ? Quantity::money($item->cost_price, $item->quantity) : 0.0);

        $writtenOff = StockWriteOffItem::withoutGlobalScopes()
            ->where('product_id', $document->id)
            ->where($uncoveredBatch)
            ->whereIn('stock_write_off_id', StockWriteOff::withoutGlobalScopes()->where('shop_id', $document->shop_id)->where('status', '!=', RecordStatus::Cancelled->value)->select('id'))
            ->get()
            ->sum(fn (StockWriteOffItem $item) => $item->cost_price !== null ? Quantity::money($item->cost_price, $item->quantity) : 0.0);

        // Came back on a return: the return itself puts that cost back into Inventory.
        $returned = \App\Models\SaleReturnItem::withoutGlobalScopes()
            ->where('product_id', $document->id)
            ->where($uncoveredBatch)
            ->where('restocked', true)
            ->whereIn('sale_return_id', \App\Models\SaleReturn::withoutGlobalScopes()->where('shop_id', $document->shop_id)->where('status', '!=', RecordStatus::Cancelled->value)->select('id'))
            ->get()
            ->sum(fn ($item) => $item->cost_price !== null ? Quantity::money($item->cost_price, $item->quantity) : 0.0);

        // Food group: taken by a recipe (a menu bill or a production run that still stands).
        $usedByRecipes = \App\Models\FoodIngredientUse::withoutGlobalScopes()
            ->where('product_id', $document->id)
            ->where($uncoveredBatch)
            ->where('shortfall', false)
            ->get()
            ->sum(fn (\App\Models\FoodIngredientUse $use) => $use->value());

        // Round B: sent from opening stock to another branch and not (yet) back in an opening batch. On its way it's
        // in Stock in transit, and short on arrival it was written off from there: StockTransferBuilder posts both.
        $transferredOut = \App\Models\StockTransferSlice::withoutGlobalScopes()
            ->whereIn('stock_in_id', StockIn::openingIdsFor($document->id))
            ->whereIn('stock_transfer_line_id', \App\Models\StockTransferLine::withoutGlobalScopes()->whereIn('stock_transfer_id', \App\Models\StockTransfer::withoutGlobalScopes()->where('shop_id', $document->shop_id)->whereIn('status', [\App\Enums\StockTransferStatus::Sent->value, \App\Enums\StockTransferStatus::Received->value])->select('id'))->select('id'))
            ->get()
            ->sum(fn (\App\Models\StockTransferSlice $slice) => $slice->cost_price !== null ? Quantity::money($slice->cost_price, Quantity::subtract($slice->quantity, $slice->quantity_received ?? 0)) : 0.0);

        $value = round($worthNow + $sold - $returned + $writtenOff + $usedByRecipes + $transferredOut, 2);

        if ($value == 0.0) {
            return [];
        }

        return [
            Line::debit(Chart::INVENTORY, $value, $document->created_at),
            Line::credit(Chart::ADJUSTMENTS, $value, $document->created_at),
        ];
    }

    public function description(Model $document): string
    {
        return 'Stock correction: '.$document->name;
    }
}
