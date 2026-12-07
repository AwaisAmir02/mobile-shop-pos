<?php

namespace App\ReportQueries;

use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Proves the stock movement log against the stock the shop sees, the way
 * LedgerHealthReport proves the ledger. Three checks, each naming the
 * products to look at:
 *
 * - mismatches(): for every product, its movements must add up to
 *   products.stock_quantity exactly. Anything else means stock changed
 *   without going through App\Actions\StockMovements (or the go-live backfill
 *   missed a sale).
 * - uncovered() (Round B): every unit of stock sits in a batch at a branch, so
 *   a product's batches must hold exactly its stock. Stock no batch covers, or
 *   batches holding more than the stock, show up here.
 * - branchMismatches() (Round B): at each branch, the product's running
 *   balance in the log (branch_balance_after) must equal what its batches
 *   there hold.
 */
class StockMovementHealth
{
    public function __construct(protected int $shopId) {}

    /** @return Collection<int, object{product_id: int, name: string, stock: int|float, logged: int|float, difference: int|float}> */
    public function mismatches(): Collection
    {
        return DB::table('products')
            ->leftJoinSub(
                DB::table('stock_movements')->where('shop_id', $this->shopId)->whereNotNull('product_id')->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as logged'),
                'm', 'm.product_id', '=', 'products.id',
            )
            ->where('products.shop_id', $this->shopId)
            ->whereRaw('products.stock_quantity <> COALESCE(m.logged, 0)')
            ->orderBy('products.name')
            ->get(['products.id as product_id', 'products.name', 'products.stock_quantity as stock', DB::raw('COALESCE(m.logged, 0) as logged')])
            ->map(function (object $row) {
                $row->stock = Quantity::normalize($row->stock);
                $row->logged = Quantity::normalize($row->logged);
                $row->difference = Quantity::subtract($row->stock, $row->logged);

                return $row;
            });
    }

    /** @return Collection<int, object{product_id: int, name: string, stock: int|float, in_batches: int|float, difference: int|float}> */
    public function uncovered(): Collection
    {
        return DB::table('products')
            ->leftJoinSub($this->batchesQuery()->groupBy('product_id')->selectRaw('product_id, SUM(quantity_remaining) as held'), 'b', 'b.product_id', '=', 'products.id')
            ->where('products.shop_id', $this->shopId)
            ->whereRaw('products.stock_quantity <> COALESCE(b.held, 0)')
            ->orderBy('products.name')
            ->get(['products.id as product_id', 'products.name', 'products.stock_quantity as stock', DB::raw('COALESCE(b.held, 0) as in_batches')])
            ->map(function (object $row) {
                $row->stock = Quantity::normalize($row->stock);
                $row->in_batches = Quantity::normalize($row->in_batches);
                $row->difference = Quantity::subtract($row->stock, $row->in_batches);

                return $row;
            });
    }

    /** @return Collection<int, object{product_id: int, name: string, branch_id: int, branch: string, logged: int|float, in_batches: int|float, difference: int|float}> */
    public function branchMismatches(): Collection
    {
        $latest = DB::table('stock_movements')
            ->where('shop_id', $this->shopId)
            ->whereNotNull('product_id')
            ->whereNotNull('branch_balance_after')
            ->groupBy('product_id', 'branch_id')
            ->selectRaw('MAX(id) as id');

        $logged = DB::table('stock_movements')
            ->whereIn('id', $latest)
            ->get(['product_id', 'branch_id', 'branch_balance_after'])
            ->mapWithKeys(fn (object $row) => [$row->product_id.'-'.$row->branch_id => Quantity::normalize($row->branch_balance_after)]);

        $held = $this->batchesQuery()
            ->whereNotNull('branch_id')
            ->groupBy('product_id', 'branch_id')
            ->selectRaw('product_id, branch_id, SUM(quantity_remaining) as held')
            ->get()
            ->mapWithKeys(fn (object $row) => [$row->product_id.'-'.$row->branch_id => Quantity::normalize($row->held)]);

        $rows = collect();

        foreach ($logged->keys()->merge($held->keys())->unique() as $key) {
            $log = $logged[$key] ?? 0;
            $batches = $held[$key] ?? 0;

            if (Quantity::compare($log, $batches) !== 0) {
                [$productId, $branchId] = array_map('intval', explode('-', $key));
                $rows->push((object) ['product_id' => $productId, 'branch_id' => $branchId, 'logged' => $log, 'in_batches' => $batches, 'difference' => Quantity::subtract($batches, $log)]);
            }
        }

        if ($rows->isEmpty()) {
            return $rows;
        }

        $names = DB::table('products')->whereIn('id', $rows->pluck('product_id'))->pluck('name', 'id');
        $branches = DB::table('branches')->whereIn('id', $rows->pluck('branch_id'))->pluck('name', 'id');

        return $rows->each(function (object $row) use ($names, $branches) {
            $row->name = $names[$row->product_id] ?? 'Product #'.$row->product_id;
            $row->branch = $branches[$row->branch_id] ?? 'Branch #'.$row->branch_id;
        })->sortBy(['name', 'branch'])->values();
    }

    public function isHealthy(): bool
    {
        return $this->mismatches()->isEmpty() && $this->uncovered()->isEmpty() && $this->branchMismatches()->isEmpty();
    }

    /** Every batch still standing, opening stock included. */
    protected function batchesQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('stock_ins')->where('shop_id', $this->shopId)->whereNotNull('product_id')->where('status', '!=', 'cancelled');
    }
}
