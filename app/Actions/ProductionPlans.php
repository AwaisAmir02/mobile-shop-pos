<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\Shop;
use App\Models\WorkOrder;
use App\Support\BillOfMaterials;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What it takes to make something, all the way down
 * (CompanyTool::ProductionPlanning): an almirah needs doors, doors need steel.
 * Only a plan. It moves no stock and posts nothing; every work order still
 * takes just its own bill of materials, one level, at its own cost.
 *
 * Each part or material, from the top down (a part used at several levels is
 * worked out once, at its deepest):
 *
 *   free  = stock + on open purchase orders + still to be made on open work
 *           orders - what other open orders need of it (the figures of
 *           PurchaseSuggestions), never below zero
 *   short = what this plan needs - free
 *
 * What is short is made (when it has a bill of materials; its own materials
 * are then worked out for that quantity) or bought. Like Purchase
 * Suggestions it counts the shop's whole stock, every branch together.
 */
class ProductionPlans
{
    /**
     * @param  ?WorkOrder  $order  the order to plan parts for: its own bill, and its own needs not counted twice
     * @return list<array{product: Product, level: int, needed: int|float, stock: int|float, promised: int|float, on_order: int|float, making: int|float, short: int|float, make: int|float, buy: int|float}>
     */
    public static function explode(Shop $shop, Product $product, mixed $quantity, ?WorkOrder $order = null): array
    {
        $bills = BillOfMaterials::of($shop->id);

        if ($order !== null) {
            $bills = $bills->with($product->id, WorkOrders::perUnit($order));
        }

        if (! $bills->isMade($product->id)) {
            throw ValidationException::withMessages(['productId' => $product->name.' has no bill of materials yet. Add what one takes on Production first.']);
        }

        $levels = $bills->levels($product->id)
            ?? throw ValidationException::withMessages(['productId' => 'The bills of materials under '.$product->name.' go round in a circle: something in them is made from itself. Correct them on Production.']);

        if (max($levels) > BillOfMaterials::MAX_LEVELS) {
            throw ValidationException::withMessages(['productId' => $product->name.' goes more than '.BillOfMaterials::MAX_LEVELS.' levels deep. Correct its bills of materials on Production.']);
        }

        unset($levels[$product->id]);
        $ids = array_keys($levels);
        $products = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('id', $ids)->get()->keyBy('id');
        $promised = self::promised($shop, $order);
        $onOrder = PurchaseSuggestions::onOrder($shop, $ids);
        $making = self::making($shop, $ids);
        $needed = Recipes::times($bills->perUnit($product->id), $quantity);
        $rows = [];

        foreach ($levels as $id => $level) {
            $part = $products->get($id);

            if ($part === null) {
                continue;
            }

            $need = $needed[$id] ?? 0;
            $free = Quantity::subtract(Quantity::sum([$part->stock_quantity, $onOrder[$id] ?? 0, $making[$id] ?? 0]), $promised[$id] ?? 0);
            $short = Quantity::compare($free, 0) > 0 ? Quantity::subtract($need, $free) : Quantity::normalize($need);
            $short = Quantity::compare($short, 0) > 0 ? $short : 0;
            $short = $part->unit->allowsDecimals() ? $short : (int) ceil((float) $short);
            $isMade = $bills->isMade($id);

            if ($isMade && $short > 0) {
                foreach (Recipes::times($bills->perUnit($id), $short) as $materialId => $more) {
                    $needed[$materialId] = Quantity::add($needed[$materialId] ?? 0, $more);
                }
            }

            $rows[] = [
                'product' => $part, 'level' => $level, 'needed' => $need,
                'stock' => Quantity::normalize($part->stock_quantity), 'promised' => $promised[$id] ?? 0, 'on_order' => $onOrder[$id] ?? 0, 'making' => $making[$id] ?? 0,
                'short' => $short, 'make' => $isMade ? $short : 0, 'buy' => $isMade ? 0 : $short,
            ];
        }

        // Parts not needed after all (enough of what they go into is free) don't belong on the plan.
        return array_values(array_filter($rows, fn (array $row) => Quantity::compare($row['needed'], 0) > 0));
    }

    /**
     * Plans the work orders: one for the product (unless $order is it) and
     * one for each part that is short, due when the first one starts.
     *
     * @param  array{due_on?: mixed, planned_start?: mixed, planned_finish?: mixed, priority?: mixed, sales_order_id?: mixed}  $schedule
     */
    public static function plan(Shop $shop, Product $product, mixed $quantity, ?WorkOrder $order, array $schedule, ?int $userId): WorkOrder
    {
        return DB::transaction(function () use ($shop, $product, $quantity, $order, $schedule, $userId) {
            // One plan at a time for a shop, so two don't both count the same free stock.
            Shop::query()->whereKey($shop->id)->lockForUpdate()->first();
            $parts = array_filter(self::explode($shop, $product, $quantity, $order), fn (array $row) => $row['make'] > 0);

            if ($order !== null && $parts === []) {
                throw ValidationException::withMessages(['plan' => 'No parts are short, so there is nothing to plan.']);
            }

            $order ??= WorkOrders::create($shop->id, $product->id, $quantity, $schedule['due_on'] ?? null, null, null, $userId, $schedule);
            $dueOn = ($order->planned_start ?? $order->due_on)?->toDateString();

            foreach ($parts as $row) {
                $part = WorkOrders::create($shop->id, $row['product']->id, $row['make'], $dueOn, null, null, $userId, [
                    'priority' => $order->priority->value,
                    'sales_order_id' => $order->sales_order_id,
                ], $order->id);
                // Made where they are needed, with stock kept per branch.
                $part->forceFill(['branch_id' => $order->branch_id])->save();
            }

            return $order;
        });
    }

    /** What open orders other than $order still need, by product. */
    protected static function promised(Shop $shop, ?WorkOrder $order): array
    {
        $promised = [];

        foreach (PurchaseSuggestions::needs($shop) as $productId => $needs) {
            $promised[$productId] = Quantity::sum(array_column(array_filter($needs, fn (array $need) => $order === null || $need['reference'] !== $order->reference()), 'quantity'));
        }

        return $promised;
    }

    /** What open work orders have still to make of each product. */
    protected static function making(Shop $shop, array $productIds): array
    {
        $orders = WorkOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->open()->whereIn('product_id', $productIds)->get(['id', 'product_id', 'quantity']);
        $made = ProductionRun::withoutGlobalScopes()->whereIn('work_order_id', $orders->modelKeys())->where('status', '!=', 'cancelled')
            ->groupBy('work_order_id')->selectRaw('work_order_id, SUM(quantity) as made')->toBase()->pluck('made', 'work_order_id');
        $making = [];

        foreach ($orders as $order) {
            $left = Quantity::subtract($order->quantity, $made[$order->id] ?? 0);

            if (Quantity::compare($left, 0) > 0) {
                $making[$order->product_id] = Quantity::add($making[$order->product_id] ?? 0, $left);
            }
        }

        return $making;
    }
}
