<?php

namespace App\Actions;

use App\Enums\RecordStatus;
use App\Enums\StockTransferStatus;
use App\Models\Branch;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockTransfer;
use App\Support\BranchContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settings > Stock per branch (Round B, B4): the owner's switch for
 * shops.branch_stock_enabled, off for every shop until turned on (decision Q8).
 *
 * Turning it on gathers all the shop's stock at Main (decision Q4): whatever
 * the batches of another branch hold goes to Main on a transfer, sent and
 * received at once (StockTransfers::gatherAtMain). Existing stock is never
 * split across branches after the fact; what another branch should hold goes
 * there afterwards on an ordinary transfer. Every sale, stock-in and return
 * recorded before stays exactly as it was.
 *
 * Turning it off puts every branch back on the shop's one stock. The batches
 * keep the branch they are at, but with one stock that no longer matters, and
 * turning it on again gathers everything at Main again. It can't be turned off
 * while a transfer is on its way: that stock is in no branch's batches.
 */
final class BranchStockSwitch
{
    public const CUTOVER_NOTE = 'Moved to Main when stock per branch was switched on';

    /**
     * What turning it on would move to Main: each other branch (archived ones
     * too) holding stock, with how many products.
     *
     * @return list<array{branch: string, archived: bool, products: int}>
     */
    public static function preview(Shop $shop): array
    {
        $mainId = BranchContext::current()->mainBranchIdFor($shop->id);
        $held = self::heldElsewhere($shop->id, $mainId);

        return self::otherBranches($shop->id, $mainId)
            ->filter(fn (Branch $branch) => isset($held[$branch->id]))
            ->map(fn (Branch $branch) => ['branch' => $branch->name, 'archived' => $branch->archived_at !== null, 'products' => (int) $held[$branch->id]])
            ->values()
            ->all();
    }

    /**
     * Switches it on and gathers the stock at Main.
     *
     * @return Collection<int, StockTransfer> the transfers that moved it
     */
    public static function turnOn(Shop $shop, ?int $userId): Collection
    {
        return DB::transaction(function () use ($shop, $userId) {
            $shop = Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();

            if ($shop->branch_stock_enabled) {
                throw ValidationException::withMessages(['branchStock' => 'Stock per branch is already on.']);
            }

            $shop->update(['branch_stock_enabled' => true]);
            $mainId = BranchContext::current()->mainBranchIdFor($shop->id);

            return self::otherBranches($shop->id, $mainId)
                ->map(fn (Branch $branch) => StockTransfers::gatherAtMain($shop->id, $branch->id, $mainId, $userId, self::CUTOVER_NOTE))
                ->filter()
                ->values();
        });
    }

    /** Back to one stock for the whole shop. */
    public static function turnOff(Shop $shop): void
    {
        DB::transaction(function () use ($shop) {
            $shop = Shop::whereKey($shop->id)->lockForUpdate()->firstOrFail();

            if (! $shop->branch_stock_enabled) {
                throw ValidationException::withMessages(['branchStock' => 'Stock per branch is already off.']);
            }

            $open = StockTransfer::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', StockTransferStatus::Sent->value)->orderBy('id')->first();

            if ($open !== null) {
                throw ValidationException::withMessages(['branchStock' => $open->reference().' is on its way. Receive or cancel it before switching stock per branch off.']);
            }

            $shop->update(['branch_stock_enabled' => false]);
        });
    }

    /** Every branch but Main, archived ones too, in the shop's own order. */
    private static function otherBranches(int $shopId, int $mainId): Collection
    {
        return Branch::withoutGlobalScopes()->where('shop_id', $shopId)->whereKeyNot($mainId)->orderBy('archived_at')->ordered()->get();
    }

    /** @return array<int, int> branch id => how many products its batches hold */
    private static function heldElsewhere(int $shopId, int $mainId): array
    {
        return StockIn::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('branch_id', '!=', $mainId)
            ->where('status', '!=', RecordStatus::Cancelled->value)
            ->where('quantity_remaining', '>', 0)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, COUNT(DISTINCT product_id) as products')
            ->pluck('products', 'branch_id')
            ->all();
    }
}
