<?php

namespace App\Services;

use App\Mail\LowStockMail;
use App\Models\Product;
use App\Models\Shop;
use App\Support\ShopOwnerEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Emails the shop owner when a product's stock falls to the "Low" level
 * (Product::isLowQuantity()). Products crossing in one transaction, e.g. a
 * sale of several items, share one email sent after it commits.
 *
 * Always the shop's whole stock, whichever branch is being looked at (Round B,
 * decision Q3). Stock on its way between branches has left products.stock_quantity
 * (StockTransfers) but is still the shop's: sending it is not checked at all
 * (quietly()), and a sale while it travels counts it back in, before and after.
 */
class LowStockAlerts
{
    /** @var array<int, array<int, array{name: string, stock: string}>> shop id => product id => item */
    protected array $pending = [];

    /** @var array<int, int> shop id => transaction level its batch was opened at */
    protected array $levels = [];

    /** Depth of quietly(): stock moving that leaves the shop's total as it was. */
    protected int $quiet = 0;

    /**
     * Runs $work without checking: a transfer being sent takes stock out of
     * products.stock_quantity into Stock in transit, and the shop's own stock
     * stays the same, so it can't be running low because of it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function quietly(callable $work): mixed
    {
        $this->quiet++;

        try {
            return $work();
        } finally {
            $this->quiet--;
        }
    }

    /** Called after a product is saved: queue it if it just went from in stock to low. */
    public function check(Product $product): void
    {
        if ($this->quiet > 0 || ! $product->wasChanged('stock_quantity') || $product->isArchived()) {
            return;
        }

        $before = $product->getOriginal('stock_quantity');

        // Cheap checks first: it went down, and to a level that could be low once
        // anything on its way is added (that only ever adds, so above the line stays above it).
        $now = \App\Support\Quantity::normalize($product->stock_quantity);

        if ($before === null || $now > Product::LOW_STOCK_THRESHOLD || \App\Support\Quantity::compare($now, $before) >= 0) {
            return;
        }

        // Only now, when it might alert: what's on its way between branches is still the shop's,
        // so the shop's stock before and after is what's here plus what's travelling.
        $onItsWay = \App\Actions\StockTransfers::inTransit($product);
        $now = \App\Support\Quantity::add($product->stock_quantity, $onItsWay);

        if (! Product::isLowQuantity($now) || \App\Support\Quantity::add($before, $onItsWay) <= Product::LOW_STOCK_THRESHOLD) {
            return;
        }

        $shopId = (int) $product->shop_id;
        $first = ! isset($this->pending[$shopId]);
        $this->pending[$shopId][$product->id] = ['name' => (string) $product->name, 'stock' => $product->unit->amount($now)];

        if ($first) {
            $this->levels[$shopId] = DB::transactionLevel();
            // Runs straight away outside a transaction, and only on commit inside one.
            DB::afterCommit(fn () => $this->flush($shopId));
        }
    }

    /** A rollback drops its afterCommit callbacks, so drop the batches it opened too. */
    public function rolledBack(): void
    {
        $level = DB::transactionLevel();

        foreach ($this->levels as $shopId => $openedAt) {
            if ($openedAt > $level) {
                unset($this->pending[$shopId], $this->levels[$shopId]);
            }
        }
    }

    public function flush(int $shopId): void
    {
        $items = array_values($this->pending[$shopId] ?? []);
        unset($this->pending[$shopId], $this->levels[$shopId]);

        if ($items === [] || ! ($shop = Shop::find($shopId)) || ! ($email = ShopOwnerEmail::for($shop))) {
            return;
        }

        try {
            Mail::to($email)->queue(new LowStockMail($shop, $items));
        } catch (\Throwable $e) {
            Log::warning('Low stock email could not be queued.', ['shop' => $shopId, 'error' => $e->getMessage()]);
        }
    }
}
