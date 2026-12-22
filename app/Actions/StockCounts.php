<?php

namespace App\Actions;

use App\Enums\StockCountStatus;
use App\Enums\WriteOffReason;
use App\Models\BinStock;
use App\Models\Product;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Support\BatchExpiry;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Counting a branch's stock. A count lists each product once, or once in each
 * of its bins and once for No bin, with what the records said when it started.
 * Posting sets the stock to what was counted through Adjust stock (a Count
 * correction, so the ledger and FIFO see it as any adjustment), measured
 * against the stock at posting, and puts the bins to what was found in them.
 */
final class StockCounts
{
    /**
     * @param  list<int>|null  $productIds  null: everything the branch holds or has in a bin
     */
    public static function start(int $shopId, int $branchId, bool $blind, ?array $productIds, ?string $note, ?int $userId): StockCount
    {
        return DB::transaction(function () use ($shopId, $branchId, $blind, $productIds, $note, $userId) {
            $pool = BranchStock::pool($shopId, $branchId);
            $branches = Bins::poolBranchIds($shopId, $branchId);
            $products = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereNull('archived_at')->where('type', '!=', 'sim')
                ->when($productIds !== null, fn ($query) => $query->whereIn('id', $productIds))
                ->when($productIds === null, fn ($query) => $query->where(fn ($q) => BranchStock::whereHeld($q, $pool)
                    ->orWhereIn('id', BinStock::withoutGlobalScopes()->where('shop_id', $shopId)->select('product_id'))))
                ->orderBy('name')->get();

            if ($products->isEmpty()) {
                throw ValidationException::withMessages(['productIds' => 'There is nothing in stock here to count. Choose the products to count.']);
            }

            $number = (int) StockCount::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
            $count = StockCount::create([
                'shop_id' => $shopId, 'branch_id' => $branchId, 'number' => $number, 'status' => StockCountStatus::Open,
                'blind' => $blind, 'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $userId,
            ]);
            $held = BranchStock::heldMap($products, $pool);
            $lines = [];

            foreach ($products as $product) {
                $bins = Bins::bins($product, $branches);
                $noBin = max(0, Quantity::subtract($held[$product->id], $bins->sum('quantity')));
                $lines[] = ['product_id' => $product->id, 'stock_location_id' => null, 'expected' => $noBin];

                foreach ($bins as $bin) {
                    $lines[] = ['product_id' => $product->id, 'stock_location_id' => $bin->stock_location_id, 'expected' => $bin->quantity];
                }
            }

            $count->lines()->createMany(array_map(fn (array $line) => $line + ['shop_id' => $shopId], $lines));

            return $count;
        });
    }

    /** @param  array<int|string, mixed>  $counted  line id => what was counted ('' clears it) */
    public static function record(StockCount $count, array $counted): void
    {
        self::assertOpen($count);
        $lines = $count->lines()->with('product')->whereIn('id', array_keys($counted))->get();

        foreach ($lines as $line) {
            $value = $counted[$line->id];

            if ($value === '' || $value === null) {
                $line->update(['counted' => null]);

                continue;
            }

            if (! is_numeric($value) || (float) $value < 0) {
                throw ValidationException::withMessages(['counted.'.$line->id => 'Enter 0 or more.']);
            }

            if ((float) $value > 0) {
                $line->product->unit->assertQuantity($value, 'counted.'.$line->id, $line->product->name);
            }

            $line->update(['counted' => Quantity::normalize($value)]);
        }
    }

    /**
     * What posting would change, product by product: what is held now and
     * what was counted. Products with nothing counted are left out.
     *
     * @return list<array{product: Product, held: int|float, counted: int|float, change: int|float, partly: bool}>
     */
    public static function changes(StockCount $count): array
    {
        $byProduct = $count->lines()->with('product')->get()->groupBy('product_id');
        $products = $byProduct->map(fn (Collection $lines) => $lines->first()->product);
        $held = BranchStock::heldMap($products->values(), BranchStock::pool((int) $count->shop_id, (int) $count->branch_id));
        $changes = [];

        foreach ($byProduct as $productId => $lines) {
            $done = $lines->whereNotNull('counted');

            if ($done->isEmpty()) {
                continue;
            }

            $counted = Quantity::sum($done->pluck('counted')->all());
            $changes[] = [
                'product' => $products[$productId],
                'held' => $held[$productId],
                'counted' => $counted,
                'change' => Quantity::subtract($counted, $held[$productId]),
                'partly' => $done->count() < $lines->count(),
            ];
        }

        return $changes;
    }

    public static function post(StockCount $count, ?int $userId): StockCount
    {
        return DB::transaction(function () use ($count, $userId) {
            $count = StockCount::withoutGlobalScopes()->whereKey($count->id)->lockForUpdate()->firstOrFail();
            self::assertOpen($count);

            if (BranchStock::sellingPool((int) $count->shop_id) !== BranchStock::pool((int) $count->shop_id, (int) $count->branch_id)) {
                throw ValidationException::withMessages(['post' => 'This count is for '.$count->branch->name.'. Switch to that branch to post it.']);
            }

            $changes = self::changes($count);

            if ($changes === []) {
                throw ValidationException::withMessages(['post' => 'Nothing has been counted yet.']);
            }

            if (($partly = collect($changes)->firstWhere('partly', true)) !== null) {
                throw ValidationException::withMessages(['post' => 'Count every bin of '.$partly['product']->name.', and its No bin line, or clear them all.']);
            }

            foreach ($changes as $change) {
                if (Quantity::compare($change['change'], 0) === 0) {
                    continue;
                }

                $product = Product::withoutGlobalScopes()->whereKey($change['product']->id)->lockForUpdate()->firstOrFail();
                $cost = StockAdjustments::defaultCost($product) ?? (float) $product->cost_price;
                StockAdjustments::adjust($product, $change['change'], WriteOffReason::CountCorrection, 'Stock count '.$count->reference(), $cost, $userId, BatchExpiry::today());
            }

            foreach ($count->lines()->with(['product', 'location'])->whereNotNull('counted')->whereNotNull('stock_location_id')->get() as $line) {
                if ($line->location !== null) {
                    Bins::set($line->location, $line->product, $line->counted);
                }
            }

            $count->update(['status' => StockCountStatus::Posted, 'posted_at' => now(), 'posted_by' => $userId]);

            return $count;
        });
    }

    public static function cancel(StockCount $count): void
    {
        self::assertOpen($count);
        $count->update(['status' => StockCountStatus::Cancelled, 'cancelled_at' => now()]);
    }

    /** Whether stock moved since the count started, so the count may be out of date. */
    public static function movedSince(StockCount $count): bool
    {
        $lines = $count->lines()->with('product')->get();
        $expected = $lines->groupBy('product_id')->map(fn (Collection $group) => Quantity::sum($group->pluck('expected')->all()));
        $held = BranchStock::heldMap($lines->pluck('product')->unique('id')->values(), BranchStock::pool((int) $count->shop_id, (int) $count->branch_id));

        return $expected->contains(fn ($quantity, $productId) => Quantity::compare($quantity, $held[$productId] ?? 0) !== 0);
    }

    protected static function assertOpen(StockCount $count): void
    {
        if ($count->status !== StockCountStatus::Open) {
            throw ValidationException::withMessages(['post' => 'This count is already '.mb_strtolower($count->status->label()).'.']);
        }
    }
}
