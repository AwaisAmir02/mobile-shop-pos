<?php

namespace App\Actions;

use App\Enums\CateringStatus;
use App\Enums\CompanyTool;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RecipeOwner;
use App\Enums\RecordStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SharedTool;
use App\Enums\WorkOrderStatus;
use App\Models\CateringEvent;
use App\Models\PoLine;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\SalesOrderLine;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Support\PurchaseSuggestion;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What to buy next, and from whom (SharedTool::PurchaseSuggestions). Only ever
 * worked out, never stored: nothing here moves stock, money or an order.
 *
 * For each product the shop buys (not archived, not a legacy SIM, and not one
 * it makes itself from a recipe):
 *
 *   needed    = what booked sales orders, confirmed catering events (their
 *               chosen menu's recipes for the headcount) and open work orders
 *               (the bill each was planned with, for the units not yet issued) still need of it
 *   projected = stock + still to come on open purchase orders - needed
 *
 * It is listed when projected is at or below its reorder level (the
 * low-stock threshold when none is set), or below zero when the level is 0
 * ("only buy it for orders"). The suggestion tops it up to twice the level,
 * or to its order-up-to level with warehouse management (exactly what the
 * orders lack at level 0), rounded up to whole pieces; the
 * purchase order form takes it from there and it can be changed there.
 *
 * Stock is the shop's whole stock (products.stock_quantity), every branch
 * together, as the low-stock email counts it. Once a purchase order is saved
 * its outstanding quantity counts as on order, so the line drops off or shrinks.
 *
 * The vendor is the product's usual vendor, else the vendor of its last Stock
 * In (GRNs write Stock In entries, so a received order counts too).
 */
class PurchaseSuggestions
{
    /** @return Collection<int, PurchaseSuggestion> vendor name first (no vendor last), the short ones first, then by product name */
    public static function for(Shop $shop, ?array $productIds = null): Collection
    {
        $needs = self::needs($shop);

        $products = Product::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->whereNull('archived_at')
            ->where('type', '!=', 'sim')
            ->whereNotIn('id', RecipeLine::withoutGlobalScopes()->where('shop_id', $shop->id)->where('recipeable_type', RecipeOwner::Product->value)->select('recipeable_id'))
            ->when($productIds !== null, fn ($query) => $query->whereIn('id', $productIds))
            // Cheap first cut; the exact rule (with what's on order) is below.
            ->where(fn ($query) => $query
                ->whereRaw('stock_quantity <= COALESCE(reorder_level, ?)', [Product::LOW_STOCK_THRESHOLD])
                ->orWhereIn('id', array_keys($needs)))
            ->with('usualVendor')
            ->orderBy('name')
            ->get();

        if ($products->isEmpty()) {
            return collect();
        }

        $ids = $products->pluck('id')->all();
        $onOrder = self::onOrder($shop, $ids);
        [$lastVendors, $lastCosts] = self::lastPurchases($shop, $ids);
        $vendors = Vendor::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('id', array_values($lastVendors))->get()->keyBy('id');

        $topsUp = $shop->usesTool(CompanyTool::Warehouse);

        return $products
            ->map(function (Product $product) use ($needs, $onOrder, $lastVendors, $lastCosts, $vendors, $topsUp) {
                $levelIsSet = $product->reorder_level !== null;
                $level = $levelIsSet ? Quantity::toThousandths($product->reorder_level) : Quantity::toThousandths(Product::LOW_STOCK_THRESHOLD);
                $productNeeds = $needs[$product->id] ?? [];
                $demand = array_sum(array_map(fn (array $need) => Quantity::toThousandths($need['quantity']), $productNeeds));
                $coming = Quantity::toThousandths($onOrder[$product->id] ?? 0);
                $projected = Quantity::toThousandths($product->stock_quantity) + $coming - $demand;

                if ($level > 0 ? $projected > $level : $projected >= 0) {
                    return null;
                }

                $upTo = $topsUp && $product->reorder_up_to !== null ? Quantity::toThousandths($product->reorder_up_to) : 2 * $level;
                $suggested = $level > 0 ? $upTo - $projected : -$projected;
                $suggested = $product->unit->allowsDecimals()
                    ? Quantity::fromThousandths($suggested)
                    : (int) ceil($suggested / 1000);

                $vendor = $product->usualVendor ?? (isset($lastVendors[$product->id]) ? $vendors->get($lastVendors[$product->id]) : null);
                $cost = $lastCosts[$product->id] ?? ($product->cost_price !== null ? (float) $product->cost_price : null);

                return new PurchaseSuggestion(
                    product: $product,
                    vendor: $vendor,
                    vendorIsUsual: $product->usualVendor !== null,
                    level: Quantity::fromThousandths($level),
                    levelIsSet: $levelIsSet,
                    stock: $product->stock_quantity,
                    onOrder: Quantity::fromThousandths($coming),
                    needs: $productNeeds,
                    suggested: $suggested,
                    cost: $cost,
                );
            })
            ->filter()
            ->sortBy([
                fn (PurchaseSuggestion $a, PurchaseSuggestion $b) => [$a->vendor === null, mb_strtolower((string) $a->vendor?->name), $a->vendor?->id] <=> [$b->vendor === null, mb_strtolower((string) $b->vendor?->name), $b->vendor?->id],
                fn (PurchaseSuggestion $a, PurchaseSuggestion $b) => [! $a->isShort(), mb_strtolower($a->product->name)] <=> [! $b->isShort(), mb_strtolower($b->product->name)],
            ])
            ->values();
    }

    /**
     * Sets a product's reorder level (blank: the low-stock threshold), usual
     * vendor (blank: the last Stock In's) and, with warehouse management, the
     * level it is topped up to (blank: twice the reorder level).
     */
    public static function setReorder(Product $product, mixed $level, mixed $vendorId, mixed $upTo = ''): Product
    {
        $level = self::level($product, $level, 'reorderLevel');
        $upTo = self::level($product, $upTo, 'reorderUpTo');

        if ($upTo !== null && Quantity::compare($upTo, $level ?? Product::LOW_STOCK_THRESHOLD) <= 0) {
            throw ValidationException::withMessages(['reorderUpTo' => 'Top it up to more than its reorder level.']);
        }

        $vendorId = filled($vendorId) ? $vendorId : null;

        if ($vendorId !== null && ! Vendor::withoutGlobalScopes()->where('shop_id', $product->shop_id)->whereKey((int) $vendorId)->exists()) {
            throw ValidationException::withMessages(['usualVendorId' => 'Choose one of your vendors.']);
        }

        $product->forceFill([
            'reorder_level' => $level,
            'reorder_up_to' => $upTo,
            'usual_vendor_id' => $vendorId !== null ? (int) $vendorId : null,
        ])->save();

        return $product;
    }

    /** A stock level typed in for $product: null when blank. */
    public static function level(Product $product, mixed $value, string $errorKey): int|float|null
    {
        $value = is_string($value) ? trim($value) : $value;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || ! Quantity::fitsScale($value) || Quantity::compare($value, Quantity::MAX) > 0) {
            throw ValidationException::withMessages([$errorKey => 'Enter a quantity of 0 or more.']);
        }

        if (! $product->unit->allowsDecimals() && ! Quantity::isWhole($value)) {
            throw ValidationException::withMessages([$errorKey => $product->name.' is counted in whole pieces.']);
        }

        return Quantity::normalize($value);
    }

    /**
     * What open orders still need, per product, with where it is needed.
     *
     * @return array<int, list<array{reference: string, kind: string, quantity: int|float, url: ?string}>>
     */
    public static function needs(Shop $shop): array
    {
        $needs = [];
        $add = function (int $productId, string $reference, string $kind, int|float $quantity, ?string $url) use (&$needs) {
            if (Quantity::compare($quantity, 0) > 0) {
                $needs[$productId][] = ['reference' => $reference, 'kind' => $kind, 'quantity' => $quantity, 'url' => $url];
            }
        };

        // Booked sales orders hold their stock until delivered (W7): still in stock, already promised.
        SalesOrderLine::withoutGlobalScopes()
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_lines.sales_order_id')
            ->where('sales_orders.shop_id', $shop->id)
            ->where('sales_orders.status', SalesOrderStatus::Booked->value)
            ->selectRaw('sales_order_lines.product_id, sales_orders.id as order_id, SUM(sales_order_lines.quantity) as total')
            ->groupBy('sales_order_lines.product_id', 'sales_orders.id')
            ->orderBy('sales_orders.id')
            ->toBase()->get()
            ->each(fn ($row) => $add((int) $row->product_id, 'SO-'.str_pad((string) $row->order_id, 6, '0', STR_PAD_LEFT), 'Booked order', Quantity::normalize($row->total), route('sales-orders.show', $row->order_id)));

        // Confirmed catering events: the chosen menu's recipes for the headcount, taken when billed.
        CateringEvent::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->where('status', CateringStatus::Confirmed->value)
            ->with(['chosenOption' => fn ($query) => $query->withoutGlobalScopes()->with(['items' => fn ($items) => $items->withoutGlobalScopes()])])
            ->orderBy('event_date')->orderBy('id')
            ->get()
            ->each(function (CateringEvent $event) use ($add) {
                foreach (CateringEvents::ingredients($event) as $productId => $quantity) {
                    $add((int) $productId, $event->reference(), 'Event on '.$event->event_date->format('d M'), $quantity, route('catering.show', $event->id));
                }
            });

        // Open work orders: the recipe for the units not issued yet (what's issued has left stock already).
        WorkOrder::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->whereIn('status', [WorkOrderStatus::Planned->value, WorkOrderStatus::Issued->value])
            ->with('product')
            ->orderBy('id')
            ->get()
            ->each(function (WorkOrder $order) use ($add) {
                $left = Quantity::subtract($order->quantity, $order->issued_quantity);

                if ($order->product === null || Quantity::compare($left, 0) <= 0) {
                    return;
                }

                foreach (Recipes::times(WorkOrders::perUnit($order), $left) as $productId => $quantity) {
                    $add((int) $productId, $order->reference(), 'Work order', $quantity, route('work-orders.show', $order->id));
                }
            });

        return $needs;
    }

    /**
     * Still to come on purchase orders that are open or partly received, the PO screen's own figure.
     *
     * @param  list<int>  $productIds
     * @return array<int, int|float>
     */
    public static function onOrder(Shop $shop, array $productIds): array
    {
        $coming = [];

        PoLine::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->whereIn('product_id', $productIds)
            ->whereHas('order', fn ($query) => $query->withoutGlobalScopes()->whereIn('status', [PurchaseOrderStatus::Open->value, PurchaseOrderStatus::PartiallyReceived->value]))
            ->with('activeGrnLines')
            ->get()
            ->each(function (PoLine $line) use (&$coming) {
                $coming[$line->product_id] = Quantity::add($coming[$line->product_id] ?? 0, $line->outstandingQuantity());
            });

        // Arrived but awaiting inspection: not in stock yet, and no longer outstanding on its order.
        foreach (Inspections::awaiting($shop->id, $productIds) as $productId => $quantity) {
            $coming[$productId] = Quantity::add($coming[$productId] ?? 0, $quantity);
        }

        return $coming;
    }

    /**
     * The vendor of each product's last Stock In that had one, and the cost of its last Stock In.
     *
     * @param  list<int>  $productIds
     * @return array{0: array<int, int>, 1: array<int, float>}
     */
    protected static function lastPurchases(Shop $shop, array $productIds): array
    {
        $latest = fn (bool $withVendor) => StockIn::withoutGlobalScopes()
            ->where('shop_id', $shop->id)
            ->whereIn('product_id', $productIds)
            ->where('status', '!=', RecordStatus::Cancelled->value)
            ->when($withVendor, fn ($query) => $query->whereNotNull('vendor_id'))
            ->when(! $withVendor, fn ($query) => $query->whereNotNull('cost_price'))
            ->groupBy('product_id')
            ->selectRaw('MAX(id) as id');

        $vendors = StockIn::withoutGlobalScopes()->whereIn('id', $latest(true))->pluck('vendor_id', 'product_id')->map(fn ($id) => (int) $id)->all();
        $costs = StockIn::withoutGlobalScopes()->whereIn('id', $latest(false))->pluck('cost_price', 'product_id')->map(fn ($cost) => (float) $cost)->all();

        return [$vendors, $costs];
    }

    /** Whether the shop has the list at all. */
    public static function enabled(?Shop $shop): bool
    {
        return (bool) $shop?->usesTool(SharedTool::PurchaseSuggestions);
    }
}
