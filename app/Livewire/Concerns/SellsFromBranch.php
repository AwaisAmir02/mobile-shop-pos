<?php

namespace App\Livewire\Concerns;

use App\Models\JobCard;
use App\Models\Product;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Support\Facades\Auth;

/**
 * The register's branch (Round B, B1). A sale is recorded at, and with
 * per-branch stock on sells only the batches of, one branch: a job card's own
 * when one is being billed, else wherever whoever is selling works (their own
 * branch, the one picked in the switcher, or Main on "All branches").
 *
 * Every stock figure the register shows or checks goes through heldHere(), so
 * a cashier never adds what the branch doesn't have. With the switch off the
 * pool is null and every figure is products.stock_quantity, as before.
 */
trait SellsFromBranch
{
    /** @var array<string, mixed> per request only: never sent to the browser */
    protected array $branchMemo = [];

    protected function sellingBranchId(): int
    {
        return $this->branchMemo['branch'] ??= (function () {
            $shopId = (int) Auth::user()->shop_id;
            $jobBranch = property_exists($this, 'jobCardId') && $this->jobCardId !== null
                ? JobCard::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($this->jobCardId)->value('branch_id')
                : null;

            return $jobBranch ? (int) $jobBranch : BranchContext::current()->recordingBranchIdFor($shopId);
        })();
    }

    /** The batches this register sells from: its branch's, or null for the shop's one pool. */
    protected function stockPool(): ?int
    {
        if (! array_key_exists('pool', $this->branchMemo)) {
            $this->branchMemo['pool'] = BranchStock::pool((int) Auth::user()->shop_id, $this->sellingBranchId());
        }

        return $this->branchMemo['pool'];
    }

    protected function heldHere(Product $product): int|float
    {
        return BranchStock::held($product, $this->stockPool());
    }

    /**
     * "Selling from [branch]": shown only when the shop keeps stock per
     * branch and has more than one, with a note when the owner is looking at
     * every branch (the sale is then Main's).
     *
     * @return array{stockPool: ?int, sellingFrom: ?string, sellingFromAllBranches: bool}
     */
    protected function sellingFromViewData(): array
    {
        $pool = $this->stockPool();
        $shopId = (int) Auth::user()->shop_id;
        $branches = $pool !== null ? BranchContext::current()->branchesFor($shopId) : collect();

        return [
            'stockPool' => $pool,
            'sellingFrom' => $branches->count() > 1 ? $branches->firstWhere('id', $pool)?->name : null,
            'sellingFromAllBranches' => $branches->count() > 1 && BranchContext::current()->scopeBranchId() === null
                && ! (property_exists($this, 'jobCardId') && $this->jobCardId !== null),
        ];
    }
}
