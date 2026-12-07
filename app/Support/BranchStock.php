<?php

namespace App\Support;

use App\Enums\RecordStatus;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockIn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Per-branch stock (Round B, B1): which stock a sale, a recipe or a write-off
 * may draw from. Every unit sits in a batch at a branch (B0), so a branch's
 * stock of a product is what its batches still hold.
 *
 * The shop switches it on (shops.branch_stock_enabled, decision Q8: off by
 * default). Off, every answer here is the shop's one pool, exactly as before:
 * pool() gives null and held() gives products.stock_quantity. On, a branch
 * sells only its own batches, and a sale it can't cover is refused naming the
 * branches that have it (decision Q1). Online channels sell from Main.
 *
 * A "pool" is what the FIFO walk and the availability checks take: a branch
 * id, or null for the whole shop.
 */
final class BranchStock
{
    public static function isOn(int $shopId): bool
    {
        return (bool) Shop::whereKey($shopId)->value('branch_stock_enabled');
    }

    /** $branchId when the shop keeps stock per branch, else null: the shop's one pool. */
    public static function pool(int $shopId, ?int $branchId): ?int
    {
        return $branchId !== null && self::isOn($shopId) ? $branchId : null;
    }

    /** Where whoever is working sells from: their own branch, the one picked in the switcher, or Main. */
    public static function sellingPool(int $shopId): ?int
    {
        return self::pool($shopId, BranchContext::current()->recordingBranchIdFor($shopId));
    }

    /**
     * The stock screens and reports show (Round B, B3): the branch picked in the
     * switcher, or a user's own branch; null on "All branches" or with one stock
     * for the shop, which is products.stock_quantity as before.
     */
    public static function viewingPool(int $shopId): ?int
    {
        return self::pool($shopId, BranchContext::current()->scopeBranchId());
    }

    /**
     * SQL for what one branch holds of the product on the outer query's row
     * (products.id), with its binding. For lists and reports that filter or
     * sort by it, and for Product::scopeWithHeldAt().
     *
     * @return array{0: string, 1: array<int, int>}
     */
    public static function heldSql(int $pool): array
    {
        return ['(SELECT COALESCE(SUM(held_batches.quantity_remaining), 0) FROM stock_ins AS held_batches WHERE held_batches.product_id = products.id AND held_batches.branch_id = ? AND held_batches.status <> ?)', [$pool, RecordStatus::Cancelled->value]];
    }

    /** WhatsApp, the online store and every platform sell from Main. */
    public static function onlinePool(int $shopId): ?int
    {
        return self::pool($shopId, BranchContext::current()->mainBranchIdFor($shopId));
    }

    /** What $pool holds of $product: its batches at that branch, or the shop's whole stock. */
    public static function held(Product $product, ?int $pool): int|float
    {
        if ($pool === null) {
            return Quantity::normalize($product->stock_quantity ?? 0);
        }

        return Quantity::normalize(self::batchesAt($pool)->where('product_id', $product->id)->sum('quantity_remaining'));
    }

    /**
     * The same for many products at once.
     *
     * @param  iterable<Product>  $products
     * @return array<int, int|float> keyed by product id
     */
    public static function heldMap(iterable $products, ?int $pool): array
    {
        $products = collect($products);

        if ($pool === null) {
            return $products->mapWithKeys(fn (Product $product) => [$product->id => Quantity::normalize($product->stock_quantity ?? 0)])->all();
        }

        $held = self::batchesAt($pool)->whereIn('product_id', $products->pluck('id'))->groupBy('product_id')->selectRaw('product_id, SUM(quantity_remaining) as held')->pluck('held', 'product_id');

        return $products->mapWithKeys(fn (Product $product) => [$product->id => Quantity::normalize($held[$product->id] ?? 0)])->all();
    }

    /** Narrows a products query to those $pool holds any of. */
    public static function whereHeld(Builder $query, ?int $pool): Builder
    {
        if ($pool === null) {
            return $query->where('stock_quantity', '>', 0);
        }

        return $query->whereExists(fn ($batches) => $batches->from('stock_ins')
            ->whereColumn('stock_ins.product_id', 'products.id')
            ->where('stock_ins.branch_id', $pool)
            ->where('stock_ins.status', '!=', RecordStatus::Cancelled->value)
            ->where('stock_ins.quantity_remaining', '>', 0));
    }

    /**
     * What each active branch holds of $product, Main first, with nothing as 0
     * (Round B, B3: the product page's breakdown).
     *
     * @return array<string, int|float> branch name => quantity
     */
    public static function byBranch(Product $product): array
    {
        $held = StockIn::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('status', '!=', RecordStatus::Cancelled->value)
            ->where('quantity_remaining', '>', 0)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, SUM(quantity_remaining) as held')
            ->pluck('held', 'branch_id');

        return BranchContext::current()->branchesFor((int) $product->shop_id)
            ->mapWithKeys(fn ($branch) => [$branch->name => Quantity::normalize($held[$branch->id] ?? 0)])
            ->all();
    }

    /**
     * Every other active branch holding some of $product, Main first.
     *
     * @return array<string, int|float> branch name => quantity
     */
    public static function elsewhere(Product $product, int $exceptBranchId): array
    {
        $held = StockIn::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->where('branch_id', '!=', $exceptBranchId)
            ->where('status', '!=', RecordStatus::Cancelled->value)
            ->where('quantity_remaining', '>', 0)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, SUM(quantity_remaining) as held')
            ->pluck('held', 'branch_id');

        return BranchContext::current()->branchesFor((int) $product->shop_id)
            ->filter(fn ($branch) => isset($held[$branch->id]))
            ->mapWithKeys(fn ($branch) => [$branch->name => Quantity::normalize($held[$branch->id])])
            ->all();
    }

    /**
     * Refuses $quantity of $product beyond what $pool holds. The shop-wide
     * message is the one every sale always gave; per branch it says how much is
     * here and which branches have it, so it can be transferred or sold there.
     */
    public static function assertCovers(Product $product, int|float|string $quantity, ?int $pool, string $errorKey): void
    {
        $held = self::held($product, $pool);

        if (Quantity::compare($held, $quantity) >= 0) {
            return;
        }

        if ($pool === null) {
            throw ValidationException::withMessages([$errorKey => 'Only '.$product->stockLabel()." left in stock for {$product->name}."]);
        }

        throw ValidationException::withMessages([$errorKey => self::shortMessage($product, $held, $pool)]);
    }

    public static function shortMessage(Product $product, int|float $held, int $pool): string
    {
        $branch = BranchContext::current()->branchesFor((int) $product->shop_id)->firstWhere('id', $pool)?->name ?? 'this branch';
        $here = Quantity::compare($held, 0) > 0 ? 'Only '.$product->unit->amount($held)." of {$product->name} at {$branch}." : "No {$product->name} at {$branch}.";
        $elsewhere = collect(self::elsewhere($product, $pool))->map(fn ($quantity, $name) => $name.' has '.$product->unit->amount($quantity))->values();

        return $here.' '.($elsewhere->isEmpty() ? 'No other branch has any.' : $elsewhere->implode(', ').'.');
    }

    /** Every batch standing at $branchId. */
    /**
     * Why $branch can't be archived as far as stock goes, or null: a transfer
     * on its way out of or into it, or (stock per branch on) stock only it can
     * sell, which would be stranded there. The Branches screen's archive.
     */
    public static function archiveBlocker(\App\Models\Branch $branch): ?string
    {
        if ($open = \App\Actions\StockTransfers::openFor($branch->id)) {
            return 'Receive or cancel '.$open->reference().' before archiving '.$branch->name.'.';
        }

        if (self::isOn((int) $branch->shop_id) && self::batchesAt($branch->id)->exists()) {
            return $branch->name.' still holds stock. Transfer it to another branch before archiving it.';
        }

        return null;
    }

    private static function batchesAt(int $branchId): \Illuminate\Database\Query\Builder
    {
        return StockIn::withoutGlobalScopes()->where('branch_id', $branchId)->where('status', '!=', RecordStatus::Cancelled->value)->where('quantity_remaining', '>', 0)->toBase();
    }
}
