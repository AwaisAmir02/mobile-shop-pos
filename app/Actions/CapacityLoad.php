<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\RecordStatus;
use App\Models\RoutingStep;
use App\Models\Shop;
use App\Models\WorkCentre;
use App\Models\WorkOrder;
use App\Support\BatchExpiry;
use App\Support\CapacityCalendar;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Load against capacity, where nothing is scheduled by itself. Each
 * open in-house work order with a routing puts the minutes its steps still
 * need on their work centres, spread over its planned dates in proportion to
 * what each centre can work each day; dates already past move to today. The
 * earliest free day is a suggestion for someone to accept, never applied.
 */
final class CapacityLoad
{
    public const LOOKAHEAD_DAYS = 365;

    /** Whether the shop plans capacity: it needs Manufacturing and Production planning too. */
    public static function enabled(Shop $shop): bool
    {
        return $shop->usesTool(CompanyTool::Capacity) && $shop->usesTool(CompanyTool::Manufacturing) && $shop->usesTool(CompanyTool::ProductionPlanning);
    }

    /** Units still to make: what it is for, less what its runs made (rejects included). */
    public static function remaining(WorkOrder $order): int|float
    {
        $made = $order->runs->where('status', '!=', RecordStatus::Cancelled)->sum(fn ($run) => (float) $run->quantity);

        return max(0, Quantity::subtract($order->quantity, $made));
    }

    /**
     * The minutes each step of an order still needs.
     *
     * @param  Collection<int, RoutingStep>  $steps  the product's routing
     * @return list<array{step: RoutingStep, minutes: float}>
     */
    public static function needs(WorkOrder $order, Collection $steps): array
    {
        $units = self::remaining($order);

        return Quantity::compare($units, 0) > 0 ? $steps->map(fn (RoutingStep $step) => ['step' => $step, 'minutes' => $step->minutesFor($units)])->all() : [];
    }

    /**
     * The board: each centre's capacity and load, day by day.
     *
     * @return array{centres: Collection<int, WorkCentre>, dates: list<string>, days: array<int, array<string, array{minutes: float, people: int, closed: ?string, load: float}>>, unscheduled: list<array{order: WorkOrder, minutes: float}>}
     */
    public static function board(Shop $shop, string $from, int $length): array
    {
        $to = CarbonImmutable::parse($from)->addDays($length - 1)->toDateString();
        $centres = self::centres($shop);
        $orders = self::orders($shop);
        $load = self::spread($shop, $centres, $orders, $from, $to);
        $days = CapacityCalendar::days($shop, $centres, $from, $to);

        foreach ($days as $centreId => $dates) {
            foreach ($dates as $date => $day) {
                $days[$centreId][$date]['load'] = round($load[$centreId][$date] ?? 0, 2);
            }
        }

        $unscheduled = $orders->filter(fn (WorkOrder $order) => $order->planned_start === null && $order->planned_finish === null)
            ->map(fn (WorkOrder $order) => ['order' => $order, 'minutes' => array_sum(array_column(self::needs($order, $order->product->routingSteps), 'minutes'))])
            ->filter(fn (array $row) => $row['minutes'] > 0)->values()->all();

        return ['centres' => $centres, 'dates' => array_keys(reset($days) ?: []), 'days' => $days, 'unscheduled' => $unscheduled];
    }

    /**
     * The earliest days an order fits in what the other orders leave free:
     * each step after the one before, from today.
     *
     * @return array{start: string, finish: string}|null null without a routing, or if it doesn't fit within a year
     */
    public static function earliest(Shop $shop, WorkOrder $order): ?array
    {
        $order->loadMissing(['runs', 'product.routingSteps']);
        $needs = self::needs($order, $order->product->routingSteps);

        if ($needs === []) {
            return null;
        }

        $today = BatchExpiry::today();
        $to = CarbonImmutable::parse($today)->addDays(self::LOOKAHEAD_DAYS)->toDateString();
        $centres = self::centres($shop);
        $load = self::spread($shop, $centres, self::orders($shop)->where('id', '!=', $order->id), $today, $to);
        $days = CapacityCalendar::days($shop, $centres, $today, $to);
        $free = [];

        foreach ($days as $centreId => $dates) {
            foreach ($dates as $date => $day) {
                $free[$centreId][$date] = max(0, $day['minutes'] - ($load[$centreId][$date] ?? 0));
            }
        }

        $cursor = $today;
        $start = null;

        foreach ($needs as $need) {
            $left = $need['minutes'];

            foreach ($free[$need['step']->work_centre_id] ?? [] as $date => $minutes) {
                if ($date < $cursor || $minutes <= 0) {
                    continue;
                }

                $start ??= $date;
                $used = min($minutes, $left);
                $free[$need['step']->work_centre_id][$date] -= $used;
                $left -= $used;
                $cursor = $date;

                if ($left <= 0.001) {
                    break;
                }
            }

            if ($left > 0.001) {
                return null;
            }
        }

        return ['start' => $start ?? $today, 'finish' => $cursor];
    }

    /** @return Collection<int, WorkCentre> */
    protected static function centres(Shop $shop): Collection
    {
        return WorkCentre::withoutGlobalScopes()->with('staff')->where('shop_id', $shop->id)->whereNull('archived_at')->orderBy('code')->get();
    }

    /** @return Collection<int, WorkOrder> open, made in-house, with a routing */
    protected static function orders(Shop $shop): Collection
    {
        return WorkOrder::withoutGlobalScopes()->with(['runs', 'product.routingSteps'])->where('shop_id', $shop->id)->open()->whereNull('job_worker_id')
            ->whereIn('product_id', RoutingStep::withoutGlobalScopes()->where('shop_id', $shop->id)->select('product_id'))->orderBy('id')->get();
    }

    /**
     * Each dated order's minutes on its centres, spread over its dates by
     * what each centre can work each day, kept for $from to $to.
     *
     * @param  Collection<int, WorkCentre>  $centres
     * @param  Collection<int, WorkOrder>  $orders
     * @return array<int, array<string, float>> centre id => date => minutes
     */
    protected static function spread(Shop $shop, Collection $centres, Collection $orders, string $from, string $to): array
    {
        $today = BatchExpiry::today();
        $spans = [];

        foreach ($orders as $order) {
            $start = $order->planned_start?->toDateString() ?? $order->planned_finish?->toDateString();

            if ($start === null) {
                continue;
            }

            $finish = max($order->planned_finish?->toDateString() ?? $start, $start);
            // Late or under way: what is left falls from today.
            $spans[$order->id] = [max($start, $today), max($finish, $today)];
        }

        if ($spans === []) {
            return [];
        }

        $calendar = CapacityCalendar::days($shop, $centres, min(array_column($spans, 0)), max(array_column($spans, 1)));
        $load = [];

        foreach ($orders as $order) {
            if (! isset($spans[$order->id])) {
                continue;
            }

            [$start, $finish] = $spans[$order->id];

            foreach (self::needs($order, $order->product->routingSteps) as $need) {
                $centreId = $need['step']->work_centre_id;
                $window = array_filter($calendar[$centreId] ?? [], fn (array $day, string $date) => $date >= $start && $date <= $finish, ARRAY_FILTER_USE_BOTH);
                $total = array_sum(array_column($window, 'minutes'));

                foreach ($total > 0 ? $window : [$start => ['minutes' => 1]] as $date => $day) {
                    if ($date >= $from && $date <= $to) {
                        $load[$centreId][$date] = ($load[$centreId][$date] ?? 0) + $need['minutes'] * ($total > 0 ? $day['minutes'] / $total : 1);
                    }
                }
            }
        }

        return $load;
    }
}
