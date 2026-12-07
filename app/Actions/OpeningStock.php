<?php

namespace App\Actions;

use App\Enums\StockInOrigin;
use App\Models\Product;
use App\Models\StockIn;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * A branch's opening stock of a product: the one batch per product per branch
 * that holds stock no document brought in (Round B, B0). It replaces "stock no
 * batch covers", so every unit of stock now sits in a batch at a branch:
 *
 * - a new product's starting stock (form, quick-create, import) goes here;
 * - stock that was sold from no batch (before B0) and comes back (a cancelled
 *   sale, a return, a write-off or recipe use undone) goes back here.
 *
 * No cost or price is stored: it follows the product's, so valuation, cost of
 * sales and the ledger (ProductStockBuilder) see exactly what they saw before.
 * The caller holds the product's row lock and moves products.stock_quantity
 * itself, through StockMovements.
 */
final class OpeningStock
{
    /** The branch's opening batch, locked; a new empty one when it has none. */
    public static function batchFor(Product $product, int $branchId): StockIn
    {
        $batch = StockIn::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('branch_id', $branchId)
            ->where('origin', StockInOrigin::Opening->value)
            ->where('status', '!=', \App\Enums\RecordStatus::Cancelled->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        return $batch ?? StockIn::withoutGlobalScopes()->create([
            'shop_id' => $product->shop_id,
            'branch_id' => $branchId,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 0,
            'unit' => $product->unit,
            'quantity_remaining' => 0,
            'payment_status' => \App\Enums\PaymentStatus::Paid,
            'amount_paid' => 0,
            'stock_date' => BatchExpiry::today(),
            'origin' => StockInOrigin::Opening,
            'note' => 'Opening stock',
            'user_id' => auth()->id(),
        ]);
    }

    /** Puts $quantity into the branch's opening batch and returns it. */
    public static function add(Product $product, int|float|string $quantity, int $branchId): StockIn
    {
        $batch = self::batchFor($product, $branchId);
        $quantity = Quantity::normalize($quantity);

        if (Quantity::compare($quantity, 0) > 0) {
            $batch->increment('quantity', $quantity, ['quantity_remaining' => Quantity::add($batch->quantity_remaining, $quantity)]);
        }

        return $batch;
    }

    /** The branch a document's stock belongs to: its own, or the shop's Main. */
    public static function branchOf(?Model $document, Product $product): int
    {
        $branchId = $document?->getAttribute('branch_id');

        return $branchId ? (int) $branchId : BranchContext::current()->mainBranchIdFor((int) $product->shop_id);
    }
}
