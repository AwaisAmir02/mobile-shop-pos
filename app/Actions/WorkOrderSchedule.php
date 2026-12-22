<?php

namespace App\Actions;

use App\Enums\WorkOrderPriority;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\WorkOrder;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The production schedule (CompanyTool::ProductionPlanning):
 * when each work order should start and finish, how urgent it is, the order
 * it is made for, and whether its materials are in stock. People set the
 * dates; nothing is scheduled by itself and no capacity is worked out.
 */
class WorkOrderSchedule
{
    /**
     * The schedule fields as typed, checked.
     *
     * @return array{planned_start: ?string, planned_finish: ?string, priority: WorkOrderPriority, sales_order_id: ?int}
     */
    public static function fields(int $shopId, array $input): array
    {
        $date = function (string $key, string $errorKey) use ($input): ?string {
            $value = $input[$key] ?? null;

            if (blank($value)) {
                return null;
            }

            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                throw ValidationException::withMessages([$errorKey => 'Enter a date.']);
            }

            return (string) $value;
        };

        $start = $date('planned_start', 'plannedStart');
        $finish = $date('planned_finish', 'plannedFinish');

        if ($start !== null && $finish !== null && $finish < $start) {
            throw ValidationException::withMessages(['plannedFinish' => 'It can\'t finish before it starts.']);
        }

        $salesOrderId = filled($input['sales_order_id'] ?? null) ? (int) $input['sales_order_id'] : null;

        if ($salesOrderId !== null && ! SalesOrder::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($salesOrderId)->exists()) {
            throw ValidationException::withMessages(['salesOrderId' => 'Choose one of your orders.']);
        }

        return [
            'planned_start' => $start,
            'planned_finish' => $finish,
            'priority' => WorkOrderPriority::tryFrom((string) ($input['priority'] ?? '')) ?? WorkOrderPriority::Normal,
            'sales_order_id' => $salesOrderId,
        ];
    }

    /** Changes an open order's dates, priority and the order it is for. */
    public static function save(WorkOrder $order, array $input): void
    {
        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['workOrder' => 'This work order is '.strtolower($order->status->label()).'.']);
        }

        $dueOn = $input['due_on'] ?? null;

        if (filled($dueOn) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dueOn)) {
            throw ValidationException::withMessages(['dueOn' => 'Enter a date.']);
        }

        $order->update(self::fields($order->shop_id, $input) + ['due_on' => filled($dueOn) ? $dueOn : null]);
    }

    /**
     * The order they should be worked on: the most urgent, then the soonest to start, then the soonest due.
     *
     * @param  Collection<int, WorkOrder>  $orders
     * @return Collection<int, WorkOrder>
     */
    public static function sorted(Collection $orders): Collection
    {
        $key = fn (WorkOrder $order) => [$order->priority->rank(), $order->planned_start?->toDateString() ?? '9999', $order->due_on?->toDateString() ?? '9999', $order->number];

        return $orders->sort(fn (WorkOrder $a, WorkOrder $b) => $key($a) <=> $key($b))->values();
    }

    /**
     * Whether each open order's materials are in stock for the units not
     * issued yet. Orders are given stock in the schedule's order, so two
     * orders that want the same steel aren't both called ready. Stock is what
     * the order would draw on (its branch's, where kept per branch).
     *
     * @return array<int, list<array{product: Product, short: int|float}>> work order id => what is short, empty when ready; an order fully issued isn't here
     */
    public static function shortages(int $shopId): array
    {
        $orders = self::sorted(WorkOrder::withoutGlobalScopes()->where('shop_id', $shopId)->open()->with('product')->get());
        $needs = $orders->mapWithKeys(fn (WorkOrder $order) => [$order->id => Recipes::times(WorkOrders::perUnit($order), max(0, (float) Quantity::subtract($order->quantity, $order->issued_quantity)))])
            ->map(fn (array $need) => array_filter($need, fn ($quantity) => Quantity::compare($quantity, 0) > 0))->filter();
        $products = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $needs->flatMap(fn (array $need) => array_keys($need))->unique())->get()->keyBy('id');
        $main = BranchContext::current()->mainBranchIdFor($shopId);
        $left = [];
        $short = [];

        foreach ($orders as $order) {
            if (! $needs->has($order->id)) {
                continue;
            }

            $pool = BranchStock::pool($shopId, (int) ($order->branch_id ?? $main));
            $left[$pool ?? 0] ??= BranchStock::heldMap($products, $pool);
            $short[$order->id] = [];

            foreach ($needs[$order->id] as $productId => $quantity) {
                $here = $left[$pool ?? 0][$productId] ?? 0;
                $has = Quantity::compare($here, 0) > 0 ? $here : 0;
                $missing = Quantity::subtract($quantity, $has);

                if (Quantity::compare($missing, 0) > 0 && $products->has($productId)) {
                    $short[$order->id][] = ['product' => $products[$productId], 'short' => $missing];
                }

                $left[$pool ?? 0][$productId] = Quantity::compare($missing, 0) > 0 ? 0 : Quantity::subtract($has, $quantity);
            }
        }

        return $short;
    }
}
