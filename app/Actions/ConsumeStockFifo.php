<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\StockIn;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Validation\ValidationException;

/**
 * All three walks count in whole thousandths (see Quantity), so a quantity
 * exactly covered by its batches leaves nothing over. Which batch goes first
 * is StockIn::scopeInSellOrder's call: oldest first, or by expiry date for a
 * shop that tracks expiry, and a branch's opening stock last. Each sub-line
 * carries its own batch's price and cost; opening stock carries the product's.
 */
class ConsumeStockFifo
{
    /**
     * Locks and decrements the oldest available batches for $product in $pool
     * (a branch's batches, or null for the shop's one pool: BranchStock::pool()).
     * In the shop's one pool any quantity no batch covers (legacy stock from
     * before every unit had a batch) falls back to the product's own price and
     * cost, as it always did. A branch never sells beyond its own batches. The
     * caller already holds a lock on $product and has checked the quantity
     * (BranchStock::assertCovers()).
     *
     * @return array<int, array{stock_in_id: ?int, quantity: int|float, cost_price: ?float, selling_price: float}>
     */
    public static function handle(Product $product, int|float|string|null $quantity, ?int $pool): array
    {
        $allocations = [];
        $remaining = Quantity::toThousandths($quantity);

        $batches = StockIn::availableBatchesFor($product->id, $pool, $product->sellsByExpiry())->lockForUpdate()->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, Quantity::toThousandths($batch->quantity_remaining));
            $batch->decrement('quantity_remaining', Quantity::fromThousandths($take));

            $allocations[] = self::allocationFromBatch($batch, $take, $product);
            $remaining -= $take;
        }

        if ($remaining > 0) {
            if ($pool !== null) {
                throw ValidationException::withMessages(['quantity' => BranchStock::shortMessage($product, Quantity::subtract($quantity, Quantity::fromThousandths($remaining)), $pool)]);
            }

            $allocations[] = self::fallbackAllocation($remaining, $product);
        }

        return $allocations;
    }

    /**
     * Draws from one chosen batch rather than the next in order, for removing
     * a specific batch's stock. Selling always goes through handle(). With a
     * branch's pool, a batch at another branch is refused.
     *
     * @return array<int, array{stock_in_id: ?int, quantity: int|float, cost_price: ?float, selling_price: float}>
     */
    public static function handleFromBatch(Product $product, StockIn $batch, int|float|string $quantity, ?int $pool): array
    {
        $batch = StockIn::whereKey($batch->id)->where('product_id', $product->id)->lockForUpdate()->firstOrFail();

        if ($pool !== null && (int) $batch->branch_id !== $pool) {
            throw ValidationException::withMessages(['quantity' => 'That batch is at another branch. Only this branch\'s own stock can be taken from here.']);
        }

        if (Quantity::compare($batch->quantity_remaining, $quantity) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Only '.$batch->unit->amount($batch->quantity_remaining).' left in that batch.']);
        }

        $take = Quantity::toThousandths($quantity);
        $batch->decrement('quantity_remaining', Quantity::fromThousandths($take));

        return [self::allocationFromBatch($batch, $take, $product)];
    }

    /**
     * Same allocation logic as handle(), without locking or mutating any
     * row — used to preview a correct split-aware total before checkout.
     *
     * @return array<int, array{stock_in_id: ?int, quantity: int|float, cost_price: ?float, selling_price: float}>
     */
    public static function preview(Product $product, int|float|string|null $quantity, ?int $pool): array
    {
        $allocations = [];
        $remaining = Quantity::toThousandths($quantity);

        $batches = StockIn::availableBatchesFor($product->id, $pool, $product->sellsByExpiry())->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, Quantity::toThousandths($batch->quantity_remaining));
            $allocations[] = self::allocationFromBatch($batch, $take, $product);
            $remaining -= $take;
        }

        if ($remaining > 0) {
            $allocations[] = self::fallbackAllocation($remaining, $product);
        }

        return $allocations;
    }

    /**
     * Same as preview(), but for an in-progress edit where this sale's own
     * existing items already hold some quantity against specific batches —
     * those batches are treated as if that quantity were already restored,
     * so the preview matches what UpdateSale will do (restore the
     * old consumption in full, then re-run FIFO fresh).
     *
     * @param  array<int, int|float>  $originalHoldingsByBatchId  stock_in_id => quantity this sale's own items currently hold against it
     * @return array<int, array{stock_in_id: ?int, quantity: int|float, cost_price: ?float, selling_price: float}>
     */
    public static function previewForEdit(Product $product, int|float|string|null $quantity, array $originalHoldingsByBatchId, ?int $pool): array
    {
        $batchIds = array_keys($originalHoldingsByBatchId);

        $batches = StockIn::query()
            ->where('product_id', $product->id)
            ->when($pool !== null, fn ($query) => $query->where('branch_id', $pool))
            ->where(fn ($query) => $query->where('quantity_remaining', '>', 0)->orWhereIn('id', $batchIds))
            ->inSellOrder($product->sellsByExpiry())
            ->get();

        $allocations = [];
        $remaining = Quantity::toThousandths($quantity);

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $virtualRemaining = Quantity::toThousandths($batch->quantity_remaining) + Quantity::toThousandths($originalHoldingsByBatchId[$batch->id] ?? 0);
            $take = min($remaining, $virtualRemaining);

            if ($take <= 0) {
                continue;
            }

            $allocations[] = self::allocationFromBatch($batch, $take, $product);
            $remaining -= $take;
        }

        if ($remaining > 0) {
            $allocations[] = self::fallbackAllocation($remaining, $product);
        }

        return $allocations;
    }

    private static function allocationFromBatch(StockIn $batch, int $thousandths, Product $product): array
    {
        // A branch's opening stock has no cost of its own: it costs what the product does, as stock no batch covered always did.
        $cost = $batch->isOpening() ? $product->cost_price : $batch->cost_price;

        return [
            'stock_in_id' => $batch->id,
            'quantity' => Quantity::fromThousandths($thousandths),
            'cost_price' => $cost !== null ? (float) $cost : null,
            'selling_price' => $batch->selling_price !== null ? (float) $batch->selling_price : (float) $product->price,
        ];
    }

    private static function fallbackAllocation(int $thousandths, Product $product): array
    {
        return [
            'stock_in_id' => null,
            'quantity' => Quantity::fromThousandths($thousandths),
            'cost_price' => $product->cost_price !== null ? (float) $product->cost_price : null,
            'selling_price' => (float) $product->price,
        ];
    }
}
