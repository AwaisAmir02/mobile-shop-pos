<?php

namespace App\Actions;

use App\Models\BranchReorderLevel;
use App\Models\Product;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Validation\ValidationException;

/**
 * Restock levels per branch, for a shop that keeps stock per branch: when a
 * branch holds a product at or below its level it is listed, with how much
 * tops it up (to its up-to level, or twice the level) and what Main holds to
 * send. Only a list: moving the stock is a transfer as always.
 */
final class BranchLevels
{
    public static function save(Product $product, int $branchId, mixed $level, mixed $upTo): ?BranchReorderLevel
    {
        $level = PurchaseSuggestions::level($product, $level, 'level');
        $upTo = PurchaseSuggestions::level($product, $upTo, 'upTo');
        $row = BranchReorderLevel::withoutGlobalScopes()->where('branch_id', $branchId)->where('product_id', $product->id)->first();

        if ($level === null) {
            $row?->delete();

            return null;
        }

        if ($upTo !== null && Quantity::compare($upTo, $level) <= 0) {
            throw ValidationException::withMessages(['upTo' => 'Top it up to more than its level.']);
        }

        $attributes = ['level' => $level, 'up_to' => $upTo];

        return $row !== null
            ? tap($row)->update($attributes)
            : BranchReorderLevel::create($attributes + ['shop_id' => $product->shop_id, 'branch_id' => $branchId, 'product_id' => $product->id]);
    }

    /**
     * The branches' products at or below their level.
     *
     * @return list<array{level: BranchReorderLevel, held: int|float, send: int|float, atMain: int|float}>
     */
    public static function due(int $shopId, int $mainBranchId): array
    {
        $levels = BranchReorderLevel::withoutGlobalScopes()->with(['product', 'branch'])->where('shop_id', $shopId)->get();
        $due = [];

        foreach ($levels->groupBy('branch_id') as $branchId => $rows) {
            $products = $rows->pluck('product');
            $held = BranchStock::heldMap($products, (int) $branchId);
            $atMain = (int) $branchId === $mainBranchId ? [] : BranchStock::heldMap($products, $mainBranchId);

            foreach ($rows as $row) {
                $have = $held[$row->product_id] ?? 0;

                if (Quantity::compare($have, $row->level) > 0) {
                    continue;
                }

                $target = $row->up_to ?? Quantity::add($row->level, $row->level);
                $send = Quantity::subtract($target, $have);
                $due[] = ['level' => $row, 'held' => $have, 'send' => $row->product->unit->allowsDecimals() ? $send : (int) ceil((float) $send), 'atMain' => $atMain[$row->product_id] ?? 0];
            }
        }

        return $due;
    }
}
