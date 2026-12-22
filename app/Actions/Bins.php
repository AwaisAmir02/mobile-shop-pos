<?php

namespace App\Actions;

use App\Models\BinStock;
use App\Models\Product;
use App\Models\StockLocation;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bins inside a branch, and how much of each product sits in which.
 *
 * Bins never hold stock of their own: they say where part of a branch's stock
 * is. Whatever isn't in a bin is "No bin", so a shop that never uses bins sees
 * nothing change. Stock leaves from No bin first, then from bins in code
 * order; settle() keeps the bins to that after every movement that takes
 * stock away, and pickList() shows the same order before it is taken.
 *
 * With one stock for the whole shop, every branch's bins share it.
 */
final class Bins
{
    /** The branch someone working now puts away into and counts. */
    public static function workingBranchId(int $shopId): int
    {
        return BranchContext::current()->recordingBranchIdFor($shopId);
    }

    public static function saveLocation(int $shopId, int $branchId, ?StockLocation $location, string $code, ?string $name): StockLocation
    {
        $code = mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $code)));

        if ($code === '' || mb_strlen($code) > 30) {
            throw ValidationException::withMessages(['code' => 'Give the bin a code of up to 30 characters, like A-01.']);
        }

        $taken = StockLocation::withoutGlobalScopes()->where('branch_id', $location?->branch_id ?? $branchId)->where('code', $code)
            ->when($location !== null, fn ($query) => $query->whereKeyNot($location->id))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['code' => 'There is already a bin '.$code.' here.']);
        }

        $attributes = ['code' => $code, 'name' => filled($name) ? mb_substr(trim($name), 0, 80) : null];

        if ($location !== null) {
            $location->update($attributes);

            return $location;
        }

        return StockLocation::create($attributes + ['shop_id' => $shopId, 'branch_id' => $branchId]);
    }

    public static function archive(StockLocation $location): void
    {
        if (BinStock::withoutGlobalScopes()->where('stock_location_id', $location->id)->exists()) {
            throw ValidationException::withMessages(['archive' => 'Empty '.$location->code.' first: move what is in it to another bin or to No bin.']);
        }

        $location->update(['archived_at' => now()]);
    }

    /** The branches whose bins share $branchId's stock: just it, or every one with one stock for the shop. */
    public static function poolBranchIds(int $shopId, int $branchId): ?array
    {
        return BranchStock::isOn($shopId) ? [$branchId] : null;
    }

    /** What $branchId's stock of $product has in no bin. */
    public static function unbinned(Product $product, int $branchId): int|float
    {
        $held = BranchStock::held($product, BranchStock::pool((int) $product->shop_id, $branchId));
        $binned = self::bins($product, self::poolBranchIds((int) $product->shop_id, $branchId))->sum('quantity');

        return max(0, Quantity::subtract($held, $binned));
    }

    /** Puts some of what is in no bin into $location. */
    public static function putAway(StockLocation $location, Product $product, mixed $quantity): void
    {
        DB::transaction(function () use ($location, $product, $quantity) {
            $product = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $quantity = self::assertQuantity($product, $quantity);
            $free = self::unbinned($product, (int) $location->branch_id);

            if (Quantity::compare($quantity, $free) > 0) {
                throw ValidationException::withMessages(['quantity' => 'Only '.$product->unit->amount($free).' of '.$product->name.' is in no bin here.']);
            }

            self::add($location, $product, $quantity);
        });
    }

    /** Moves stock from one bin to another, or to No bin when $to is null. */
    public static function move(StockLocation $from, ?StockLocation $to, Product $product, mixed $quantity): void
    {
        if ($to !== null && $to->id === $from->id) {
            throw ValidationException::withMessages(['toId' => 'Choose a different bin.']);
        }

        if ($to !== null && ! in_array((int) $to->branch_id, self::poolBranchIds((int) $from->shop_id, (int) $from->branch_id) ?? [(int) $to->branch_id], true)) {
            throw ValidationException::withMessages(['toId' => 'That bin is at another branch. Transfer the stock there first.']);
        }

        DB::transaction(function () use ($from, $to, $product, $quantity) {
            $product = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $quantity = self::assertQuantity($product, $quantity, 'moveQuantity');
            $there = self::inBin($from, $product->id);

            if (Quantity::compare($quantity, $there) > 0) {
                throw ValidationException::withMessages(['moveQuantity' => 'Only '.$product->unit->amount($there).' of '.$product->name.' is in '.$from->code.'.']);
            }

            self::add($from, $product, Quantity::subtract(0, $quantity));

            if ($to !== null) {
                self::add($to, $product, $quantity);
            }
        });
    }

    /** Sets what a bin holds of a product, as a count found it. */
    public static function set(StockLocation $location, Product $product, mixed $quantity): void
    {
        self::add($location, $product, Quantity::subtract($quantity, self::inBin($location, $product->id)));
    }

    /**
     * Keeps a product's bins within what is left after stock was taken away:
     * whatever they hold over that comes out of them in code order.
     *
     * @param  array<int, int|float>  $branchHeld  branch id => what each branch stock was taken from holds now
     * @param  int|float  $shopHeld  what the whole shop holds now, for a shop with one stock
     */
    public static function settle(Product $product, array $branchHeld, int|float $shopHeld): void
    {
        if (! BinStock::withoutGlobalScopes()->where('product_id', $product->id)->exists()) {
            return;
        }

        $held = BranchStock::isOn((int) $product->shop_id) ? $branchHeld : [0 => $shopHeld];

        foreach ($held as $branchId => $left) {
            $bins = self::bins($product, $branchId === 0 ? null : [$branchId]);
            $over = Quantity::subtract($bins->sum('quantity'), max(0, $left));

            foreach ($bins as $bin) {
                if (Quantity::compare($over, 0) <= 0) {
                    break;
                }

                $take = Quantity::compare($bin->quantity, $over) < 0 ? $bin->quantity : $over;
                self::add($bin->location, $product, Quantity::subtract(0, $take));
                $over = Quantity::subtract($over, $take);
            }
        }
    }

    /**
     * Where to take $needs from, in the order stock leaves: No bin first, then
     * bins by code. Anything the branch doesn't hold isn't listed.
     *
     * @param  array<int, int|float|string>  $needs  product id => quantity
     * @return list<array{product: Product, from: list<array{bin: ?StockLocation, quantity: int|float}>}>
     */
    public static function pickList(int $shopId, int $branchId, array $needs): array
    {
        $products = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', array_keys($needs))->orderBy('name')->get();
        $branches = self::poolBranchIds($shopId, $branchId);
        $bins = BinStock::withoutGlobalScopes()->with('location')->whereIn('product_id', $products->modelKeys())
            ->whereHas('location', fn ($query) => $query->withoutGlobalScopes()->when($branches !== null, fn ($q) => $q->whereIn('branch_id', $branches)))
            ->get()->sortBy(fn (BinStock $bin) => $bin->location->code)->groupBy('product_id');
        $held = BranchStock::heldMap($products, BranchStock::pool($shopId, $branchId));
        $list = [];

        foreach ($products as $product) {
            $productBins = $bins->get($product->id, collect());
            $left = min(Quantity::normalize($needs[$product->id]), $held[$product->id] ?? 0);
            $noBin = max(0, Quantity::subtract($held[$product->id] ?? 0, $productBins->sum('quantity')));
            $from = [];

            foreach ([['bin' => null, 'quantity' => $noBin], ...$productBins->map(fn (BinStock $bin) => ['bin' => $bin->location, 'quantity' => $bin->quantity])] as $place) {
                if (Quantity::compare($left, 0) <= 0) {
                    break;
                }

                $take = Quantity::compare($place['quantity'], $left) < 0 ? $place['quantity'] : $left;

                if (Quantity::compare($take, 0) > 0) {
                    $from[] = ['bin' => $place['bin'], 'quantity' => $take];
                    $left = Quantity::subtract($left, $take);
                }
            }

            $list[] = ['product' => $product, 'from' => $from];
        }

        return $list;
    }

    /** @return Collection<int, BinStock> a product's bins among $branchIds (null: all), in code order */
    public static function bins(Product $product, ?array $branchIds): Collection
    {
        return BinStock::withoutGlobalScopes()->with('location')->where('product_id', $product->id)
            ->whereHas('location', fn ($query) => $query->withoutGlobalScopes()->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds)))
            ->get()->sortBy(fn (BinStock $bin) => $bin->location->code)->values();
    }

    protected static function inBin(StockLocation $location, int $productId): int|float
    {
        return BinStock::withoutGlobalScopes()->where('stock_location_id', $location->id)->where('product_id', $productId)->value('quantity') ?? 0;
    }

    protected static function add(StockLocation $location, Product $product, int|float|string $change): void
    {
        $row = BinStock::withoutGlobalScopes()->where('stock_location_id', $location->id)->where('product_id', $product->id)->lockForUpdate()->first();
        $quantity = Quantity::add($row?->quantity ?? 0, $change);

        if (Quantity::compare($quantity, 0) <= 0) {
            $row?->delete();

            return;
        }

        $row !== null
            ? $row->update(['quantity' => $quantity])
            : BinStock::create(['shop_id' => $location->shop_id, 'stock_location_id' => $location->id, 'product_id' => $product->id, 'quantity' => $quantity]);
    }

    protected static function assertQuantity(Product $product, mixed $quantity, string $errorKey = 'quantity'): int|float
    {
        $product->unit->assertQuantity($quantity, $errorKey, $product->name);

        if (! is_numeric($quantity) || Quantity::compare($quantity, 0) <= 0) {
            throw ValidationException::withMessages([$errorKey => 'Enter how much.']);
        }

        return Quantity::normalize($quantity);
    }
}
