<?php

namespace App\Actions;

use App\Enums\LoadSheetStatus;
use App\Enums\SalesOrderStatus;
use App\Models\LoadSheet;
use App\Models\LoadSheetItem;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A van's day (W7): booked orders go on a load sheet, the van is loaded from
 * its loading list, each stop is delivered (SalesOrders::deliver) or brought
 * back, and the sheet is settled once none is left booked on it. A load sheet
 * moves no stock or money itself; only delivery does.
 *
 * Van stock: what was loaded is recorded per product (recordLoad, the loading
 * list unless changed) and what came back is counted at settlement. What
 * should be on the van is loaded less delivered; the count against it shows
 * anything short or over. Recording it is optional: a sheet without it
 * settles as before.
 */
class LoadSheets
{
    /** @param  list<int>  $orderIds */
    public static function create(array $orderIds, string $loadDate, ?string $vehicle, ?string $driver, ?int $salesmanId, ?int $routeId, ?string $note, ?int $userId): LoadSheet
    {
        if ($orderIds === []) {
            throw ValidationException::withMessages(['orderIds' => 'Choose the orders going on this van.']);
        }

        return DB::transaction(function () use ($orderIds, $loadDate, $vehicle, $driver, $salesmanId, $routeId, $note, $userId) {
            $orders = SalesOrder::whereIn('id', $orderIds)->lockForUpdate()->get();

            if ($orders->contains(fn (SalesOrder $o) => ! $o->isOpen() || $o->load_sheet_id !== null)) {
                throw ValidationException::withMessages(['orderIds' => 'Some of those orders are already on a van, delivered or cancelled.']);
            }

            $sheet = LoadSheet::create([
                'load_date' => $loadDate,
                'vehicle' => filled($vehicle) ? mb_substr($vehicle, 0, 60) : null,
                'driver' => filled($driver) ? mb_substr($driver, 0, 80) : null,
                'salesman_id' => $salesmanId,
                'route_id' => $routeId,
                'status' => LoadSheetStatus::Open,
                'note' => filled($note) ? mb_substr($note, 0, 255) : null,
                'user_id' => $userId,
            ]);

            SalesOrder::whereIn('id', $orders->pluck('id'))->update(['load_sheet_id' => $sheet->id]);

            return $sheet;
        });
    }

    /** What to load: every product on the sheet's undelivered orders, totalled. */
    public static function loadingList(LoadSheet $sheet): array
    {
        return SalesOrderLine::query()
            ->whereIn('sales_order_id', $sheet->orders()->where('status', SalesOrderStatus::Booked->value)->pluck('id'))
            ->with('product')
            ->get()
            ->groupBy('product_id')
            ->map(fn ($lines) => [
                'product_id' => (int) $lines->first()->product_id,
                'product' => $lines->first()->product_name,
                'quantity' => Quantity::sum($lines->pluck('quantity')),
                'pack_name' => $lines->first()->product?->pack_name,
                'pack_size' => $lines->first()->product?->pack_size,
                'unit' => $lines->first()->product?->unit,
            ])
            ->sortBy('product')
            ->values()
            ->all();
    }

    /** @return Collection<int, SalesOrder> the sheet's orders in visiting order (the customers' route order) */
    public static function stops(LoadSheet $sheet): Collection
    {
        return $sheet->orders()->with(['customer', 'sale'])->get()
            ->sortBy(fn (SalesOrder $order) => sprintf('%06d|%s', $order->customer?->route_sequence ?? 999999, $order->customer?->name))
            ->values();
    }

    /** Not delivered (shop closed, refused…): off the van, booked again for another day. */
    public static function bringBack(SalesOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $order = SalesOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($order->isOpen()) {
                $order->update(['load_sheet_id' => null]);
            }
        });
    }

    /**
     * The day is done: every order on it was delivered or brought back. A van
     * whose load was recorded also needs what came back, product by product.
     *
     * @param  array<int, mixed>  $returned  product id => quantity counted back
     */
    public static function settle(LoadSheet $sheet, array $returned = []): void
    {
        DB::transaction(function () use ($sheet, $returned) {
            $sheet = LoadSheet::whereKey($sheet->id)->lockForUpdate()->firstOrFail();

            if ($sheet->orders()->where('status', SalesOrderStatus::Booked->value)->exists()) {
                throw ValidationException::withMessages(['settle' => 'Mark every order on this van delivered or not delivered first.']);
            }

            foreach ($sheet->items()->get() as $item) {
                $count = $returned[$item->product_id] ?? null;

                if (! is_numeric($count) || (float) $count < 0) {
                    throw ValidationException::withMessages(["returned.{$item->product_id}" => 'Count what came back of '.$item->product_name.'.']);
                }

                $item->update(['returned' => Quantity::normalize($count)]);
            }

            $sheet->update(['status' => LoadSheetStatus::Settled, 'settled_at' => now()]);
        });
    }

    /**
     * What went out on the van, product by product: replaces what was recorded
     * before. A product left at nothing is taken off.
     *
     * @param  array<int, mixed>  $loaded  product id => quantity
     */
    public static function recordLoad(LoadSheet $sheet, array $loaded): void
    {
        DB::transaction(function () use ($sheet, $loaded) {
            $sheet = LoadSheet::whereKey($sheet->id)->lockForUpdate()->firstOrFail();

            if (! $sheet->isOpen()) {
                throw ValidationException::withMessages(['loaded' => 'This van is settled.']);
            }

            $products = Product::query()->whereIn('id', array_keys($loaded))->get()->keyBy('id');

            foreach ($loaded as $productId => $quantity) {
                $product = $products[$productId] ?? null;

                if ($product === null || ! is_numeric($quantity) || (float) $quantity < 0) {
                    throw ValidationException::withMessages(["loaded.{$productId}" => 'Enter what was loaded.']);
                }

                if (Quantity::compare($quantity, 0) > 0) {
                    $product->unit->assertQuantity($quantity, "loaded.{$productId}", $product->name);
                }
            }

            $sheet->items()->delete();

            foreach ($loaded as $productId => $quantity) {
                if (Quantity::compare($quantity, 0) > 0) {
                    $sheet->items()->create([
                        'shop_id' => $sheet->shop_id,
                        'product_id' => $productId,
                        'product_name' => $products[$productId]->name,
                        'loaded' => Quantity::normalize($quantity),
                    ]);
                }
            }
        });
    }

    /**
     * The van's stock, product by product: loaded, delivered (on the sheet's
     * delivered orders), what should be on it, and once counted what came back
     * and the difference (negative: short).
     *
     * @return list<array{product_id: int, product: string, loaded: int|float, delivered: int|float, on_van: int|float, returned: int|float|null, difference: int|float|null}>
     */
    public static function vanStock(LoadSheet $sheet): array
    {
        $items = $sheet->items()->orderBy('product_name')->get();

        if ($items->isEmpty()) {
            return [];
        }

        $saleIds = $sheet->orders()->where('status', SalesOrderStatus::Delivered->value)->whereNotNull('sale_id')->pluck('sale_id');
        $delivered = SaleItem::query()
            ->whereIn('sale_id', $saleIds)
            ->whereIn('product_id', $items->pluck('product_id'))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as total')
            ->toBase()->get()
            ->mapWithKeys(fn ($row) => [(int) $row->product_id => Quantity::normalize($row->total)]);

        return $items->map(function (LoadSheetItem $item) use ($delivered) {
            $out = $delivered[$item->product_id] ?? 0;
            $onVan = Quantity::subtract($item->loaded, $out);

            return [
                'product_id' => $item->product_id,
                'product' => $item->product_name,
                'loaded' => $item->loaded,
                'delivered' => $out,
                'on_van' => $onVan,
                'returned' => $item->returned,
                'difference' => $item->returned === null ? null : Quantity::subtract($item->returned, $onVan),
            ];
        })->values()->all();
    }
}
