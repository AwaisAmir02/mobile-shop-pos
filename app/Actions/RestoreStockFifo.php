<?php

namespace App\Actions;

use App\Enums\StockMovementKind;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\StockIn;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class RestoreStockFifo
{
    /**
     * Restores each item's quantity to the exact batch it was drawn from
     * (or directly to the product's stock_quantity for a legacy/unbatched
     * item), mirroring the batch it was originally consumed from rather
     * than re-running FIFO. Caller must already be inside a transaction.
     * Each item is a stock movement of $kind on $source (StockMovements).
     *
     * @param  Collection<int, SaleItem|\App\Models\StockWriteOffItem>  $items
     * @return array<int, string> product names that could not be restocked because the product no longer exists
     */
    public static function handle(Collection $items, StockMovementKind $kind, Model $source, string $movedOn, ?int $userId): array
    {
        $skipped = [];

        foreach ($items as $item) {
            if ($item->product_id === null) {
                $skipped[] = $item->product_name;

                continue;
            }

            if ($item->stock_in_id !== null) {
                $batch = StockIn::withoutGlobalScopes()->whereKey($item->stock_in_id)->lockForUpdate()->first();

                if ($batch === null) {
                    $skipped[] = $item->product_name;

                    continue;
                }

                $batch->increment('quantity_remaining', Quantity::normalize($item->quantity));
            }

            $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

            if ($product === null) {
                $skipped[] = $item->product_name;

                continue;
            }

            $quantity = Quantity::normalize($item->quantity);
            StockMovements::move($product, $quantity, $kind, $source, $movedOn, $userId, [
                ['quantity' => $quantity, 'stock_in_id' => $item->stock_in_id, 'cost_price' => $item->cost_price, 'line_id' => $item->id],
            ]);
        }

        return $skipped;
    }

    /**
     * Part of one item back to the exact batch it was sold from (or to the
     * product's own stock for an item that had no batch). Never re-runs the
     * sell order, so no other batch and no later sale's cost can move. The
     * caller checks the quantity against what's left to return and must
     * already be inside a transaction.
     *
     * @return bool false when the product or its batch no longer exists
     */
    public static function restoreFromItem(SaleItem $item, int|float|string $quantity, StockMovementKind $kind, Model $source, string $movedOn, ?int $userId, ?int $lineId = null): bool
    {
        if ($item->product_id === null) {
            return false;
        }

        $quantity = Quantity::normalize($quantity);
        $batch = null;

        if ($item->stock_in_id !== null) {
            $batch = StockIn::withoutGlobalScopes()->whereKey($item->stock_in_id)->lockForUpdate()->first();

            if ($batch === null) {
                return false;
            }
        }

        $product = Product::withoutGlobalScopes()->whereKey($item->product_id)->lockForUpdate()->first();

        if ($product === null) {
            return false;
        }

        $batch?->increment('quantity_remaining', $quantity);
        StockMovements::move($product, $quantity, $kind, $source, $movedOn, $userId, [
            ['quantity' => $quantity, 'stock_in_id' => $item->stock_in_id, 'cost_price' => $item->cost_price, 'line_id' => $lineId ?? $item->id],
        ]);

        return true;
    }
}
