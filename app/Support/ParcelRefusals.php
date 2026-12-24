<?php

namespace App\Support;

use App\Enums\RecordStatus;
use App\Enums\ShipmentStatus;
use App\Models\SaleReturn;
use App\Models\Shipment;

/**
 * Parcels that came back undelivered to a phone number (O5), and orders sent
 * to it that were returned after delivery, so an order from someone who did
 * either before can be confirmed, asked for an advance, or turned down before
 * it's packed. Pakistani sellers flag from the first refusal: the shop pays
 * the courier both ways and gets nothing.
 *
 * Matched on the normalised phone (PhoneNumber::normalize), across this shop's
 * parcels and delivered orders only; a number is never shared with another
 * shop. Worked out from what's recorded, never stored.
 */
class ParcelRefusals
{
    /** @return array{count: int, returns: int, last: ?\Illuminate\Support\Carbon, tracking: list<string>} */
    public static function forPhone(int $shopId, ?string $phone, ?int $exceptSaleId = null): array
    {
        $key = PhoneNumber::normalize($phone);

        if ($key === null) {
            return ['count' => 0, 'returns' => 0, 'last' => null, 'tracking' => []];
        }

        $returned = Shipment::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('consignee_phone_key', $key)
            ->whereIn('status', [ShipmentStatus::Returning->value, ShipmentStatus::Returned->value])
            ->when($exceptSaleId !== null, fn ($query) => $query->where(fn ($q) => $q->whereNull('sale_id')->orWhere('sale_id', '!=', $exceptSaleId)))
            ->latest('id')
            ->get(['tracking_number', 'returned_at', 'updated_at']);

        return [
            'count' => $returned->count(),
            'returns' => self::returnsFor($shopId, [$key], $exceptSaleId)[$key] ?? 0,
            'last' => $returned->first()?->returned_at ?? $returned->first()?->updated_at,
            'tracking' => $returned->pluck('tracking_number')->take(5)->all(),
        ];
    }

    /**
     * The same, for a whole list of orders at once (two queries, whatever the
     * list's length), keyed by the normalised phone. Numbers with nothing
     * against them are left out.
     *
     * @param  list<?string>  $phones
     * @return array<string, array{count: int, returns: int}>
     */
    public static function forPhones(int $shopId, array $phones): array
    {
        $keys = array_values(array_unique(array_filter(array_map(fn (?string $phone) => PhoneNumber::normalize($phone), $phones))));

        if ($keys === []) {
            return [];
        }

        $refused = Shipment::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->whereIn('consignee_phone_key', $keys)
            ->whereIn('status', [ShipmentStatus::Returning->value, ShipmentStatus::Returned->value])
            ->groupBy('consignee_phone_key')
            ->selectRaw('consignee_phone_key, COUNT(*) as total')
            ->pluck('total', 'consignee_phone_key');
        $returns = self::returnsFor($shopId, $keys);
        $flags = [];

        foreach ($keys as $key) {
            $count = (int) ($refused[$key] ?? 0);
            $back = $returns[$key] ?? 0;

            if ($count + $back > 0) {
                $flags[$key] = ['count' => $count, 'returns' => $back];
            }
        }

        return $flags;
    }

    /** The flag for one phone out of forPhones()'s result. @return array{count: int, returns: int}|null */
    public static function flagFor(array $flags, ?string $phone): ?array
    {
        $key = PhoneNumber::normalize($phone);

        return $key === null ? null : ($flags[$key] ?? null);
    }

    /**
     * Delivered orders to these numbers that came back (a return on the sale),
     * one per sale however many returns it had.
     *
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    protected static function returnsFor(int $shopId, array $keys, ?int $exceptSaleId = null): array
    {
        return SaleReturn::withoutGlobalScopes()
            ->join('sale_deliveries', 'sale_deliveries.sale_id', '=', 'sale_returns.sale_id')
            ->where('sale_returns.shop_id', $shopId)
            ->where('sale_returns.status', RecordStatus::Active->value)
            ->whereIn('sale_deliveries.phone_key', $keys)
            ->when($exceptSaleId !== null, fn ($query) => $query->where('sale_returns.sale_id', '!=', $exceptSaleId))
            ->groupBy('sale_deliveries.phone_key')
            ->selectRaw('sale_deliveries.phone_key, COUNT(DISTINCT sale_returns.sale_id) as total')
            ->pluck('total', 'sale_deliveries.phone_key')
            ->map(fn ($total) => (int) $total)
            ->all();
    }
}
