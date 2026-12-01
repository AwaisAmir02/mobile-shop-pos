<?php

namespace App\ReportQueries;

use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Proves the stock movement log against the stock the shop sees, the way
 * LedgerHealthReport proves the ledger: for every product, its movements must
 * add up to products.stock_quantity exactly. Anything else means stock changed
 * without going through App\Actions\StockMovements (or the go-live backfill
 * missed a sale), and names the products to look at.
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

    public function isHealthy(): bool
    {
        return $this->mismatches()->isEmpty();
    }
}
