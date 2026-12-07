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
     * Restores each item's quantity to the exact batch it was drawn from,
     * mirroring the batch it was originally consumed from rather than
     * re-running FIFO. An item sold before every unit of stock had a batch
     * (no stock_in_id) goes back to the opening stock of $source's branch
     * (OpeningStock), so nothing comes back uncovered. Caller must already be
     * inside a transaction. Each item is a stock movement of $kind on $source.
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

            $batch = null;

            if ($item->stock_in_id !== null) {
                $batch = StockIn::withoutGlobalScopes()->whereKey($item->stock_in_id)->lockForUpdate()->first();

                if ($batch === null) {
                    $skipped[] = $item->product_name;

                    continue;
                }
            }

            $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

            if ($product === null) {
                $skipped[] = $item->product_name;

                continue;
            }

            $quantity = Quantity::normalize($item->quantity);

            if ($batch !== null) {
                $batch->increment('quantity_remaining', $quantity);
            } else {
                $batch = OpeningStock::add($product, $quantity, OpeningStock::branchOf($source, $product));
            }

            StockMovements::move($product, $quantity, $kind, $source, $movedOn, $userId, [
                ['quantity' => $quantity, 'stock_in_id' => $batch->id, 'cost_price' => $item->cost_price, 'line_id' => $item->id],
            ]);
        }

        return $skipped;
    }

    /**
     * Part of one item back to the exact batch it was sold from (or, for an
     * item sold before every unit had a batch, to the opening stock of
     * $source's branch). Never re-runs the sell order, so no other batch and
     * no later sale's cost can move. The caller checks the quantity against
     * what's left to return and must already be inside a transaction.
     *
     * @return StockIn|null the batch it went back to; null when the product or its batch no longer exists
     */
    public static function restoreFromItem(SaleItem $item, int|float|string $quantity, StockMovementKind $kind, Model $source, string $movedOn, ?int $userId, ?int $lineId = null): ?StockIn
    {
        if ($item->product_id === null) {
            return null;
        }

        $quantity = Quantity::normalize($quantity);
        $batch = null;

        if ($item->stock_in_id !== null) {
            $batch = StockIn::withoutGlobalScopes()->whereKey($item->stock_in_id)->lockForUpdate()->first();

            if ($batch === null) {
                return null;
            }
        }

        $product = Product::withoutGlobalScopes()->whereKey($item->product_id)->lockForUpdate()->first();

        if ($product === null) {
            return null;
        }

        if ($batch !== null) {
            $batch->increment('quantity_remaining', $quantity);
        } else {
            $batch = OpeningStock::add($product, $quantity, OpeningStock::branchOf($source, $product));
        }

        StockMovements::move($product, $quantity, $kind, $source, $movedOn, $userId, [
            ['quantity' => $quantity, 'stock_in_id' => $batch->id, 'cost_price' => $item->cost_price, 'line_id' => $lineId ?? $item->id],
        ]);

        return $batch;
    }
}
