<?php

namespace App\Support;

use App\Enums\LoadSheetStatus;
use App\Enums\SalesOrderStatus;
use App\Models\DeliveryRoute;
use App\Models\LoadSheet;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Billing\Entitlements;
use Illuminate\Support\Collection;

/**
 * What the My Route phone screen shows one person: the routes they book
 * (DeliveryRoute::booker_id) and the vans they take out (LoadSheet::salesman_id).
 * The owner sees every route and every van, to book or deliver for someone
 * off sick. Nobody else sees anyone else's.
 */
final class FieldRep
{
    /** @return Collection<int, DeliveryRoute> active routes, the ones visited today first */
    public static function routes(User $user): Collection
    {
        $today = strtolower(now(Entitlements::TIMEZONE)->format('D'));

        return DeliveryRoute::query()
            ->where('is_active', true)
            ->when(! $user->is_owner, fn ($query) => $query->where('booker_id', $user->id))
            ->orderBy('name')
            ->get()
            ->sortBy(fn (DeliveryRoute $route) => self::visitsOn($route, $today) ? 0 : 1)
            ->values();
    }

    /** Whether the route is visited on a day ("mon"…"sun"); a route with no days set is any day's. */
    public static function visitsOn(DeliveryRoute $route, string $day): bool
    {
        return empty($route->visit_days) || in_array($day, $route->visit_days, true);
    }

    /** @return Collection<int, LoadSheet> vans out now (open load sheets), newest first */
    public static function sheets(User $user): Collection
    {
        return LoadSheet::query()
            ->where('status', LoadSheetStatus::Open->value)
            ->when(! $user->is_owner, fn ($query) => $query->where('salesman_id', $user->id))
            ->latest('load_date')
            ->latest('id')
            ->get();
    }

    /** A booked order on one of this person's vans, or null. */
    public static function stop(User $user, int $orderId): ?SalesOrder
    {
        $sheetIds = self::sheets($user)->pluck('id');

        return SalesOrder::query()->whereIn('load_sheet_id', $sheetIds)->find($orderId);
    }

    /** Whether the order is still waiting on one of this person's vans. */
    public static function isWaiting(SalesOrder $order): bool
    {
        return $order->status === SalesOrderStatus::Booked && $order->load_sheet_id !== null;
    }
}
