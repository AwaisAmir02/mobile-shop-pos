<?php

namespace App\Support;

use App\Models\Product;
use App\Models\StockIn;
use Illuminate\Support\Collection;

/**
 * What stock on hand is worth, product by product: the one calculation behind
 * the Products report's two totals and the Stock in Hand report's rows.
 *
 * Each product is valued batch by batch (a product with two batches at two
 * different prices is not one blended figure), with any quantity not covered
 * by a batch (legacy stock from before batch tracking, or a count typed on
 * the product) valued at the product's own price and cost.
 */
final class StockValuation
{
    /**
     * @param  Collection<int, Product>  $products
     * @return array<int, array{batchSelling: float, batchCost: float, uncoveredSelling: float, uncoveredCost: float}> keyed by product id
     */
    public static function parts(Collection $products): array
    {
        $batchesByProduct = StockIn::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->where('quantity_remaining', '>', 0)
            ->get()
            ->groupBy('product_id');

        $parts = [];

        foreach ($products as $product) {
            $batches = $batchesByProduct->get($product->id, collect());
            $remainingInBatches = Quantity::sum($batches->pluck('quantity_remaining'));
            $uncovered = max(0, Quantity::subtract($product->stock_quantity, $remainingInBatches));

            $parts[$product->id] = [
                'batchSelling' => (float) $batches->sum(fn (StockIn $batch) => $batch->quantity_remaining * (float) ($batch->selling_price ?? $product->price)),
                'batchCost' => (float) $batches->sum(fn (StockIn $batch) => $batch->quantity_remaining * (float) ($batch->cost_price ?? $product->cost_price ?? 0)),
                'uncoveredSelling' => $uncovered * (float) $product->price,
                'uncoveredCost' => $uncovered * (float) ($product->cost_price ?? 0),
            ];
        }

        return $parts;
    }
}
