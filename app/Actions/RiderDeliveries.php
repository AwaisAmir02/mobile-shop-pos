<?php

namespace App\Actions;

use App\Enums\CourierKey;
use App\Enums\SalePaymentMethod;
use App\Enums\ShipmentStatus;
use App\Models\CourierSettlement;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\Shop;
use App\Support\BatchExpiry;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The shop's own riders (Food group P1). A rider is one of the shop's staff
 * (Employee) taking a delivery bill out and bringing the cash back. It is
 * the courier cash-on-delivery path with the shop's own person as the
 * courier, not a second one: the bill's unpaid part is a parcel
 * (CourierKey::OwnRider, cod_tracked) held by the rider, so it is in no
 * customer's dues while they have it, and when they hand the cash in it is
 * recorded through CourierSettlements::record, which pays each bill
 * (SalePaymentMethod::Courier) and puts the money into cash once, on the
 * day it came in (MoneyFlow, CourierSettlementBuilder). A rider charges
 * nothing, so their settlement has no deductions.
 */
class RiderDeliveries
{
    public static function dispatch(Sale $sale, int $riderId, ?int $userId): Shipment
    {
        $rider = Employee::withoutGlobalScopes()->where('shop_id', $sale->shop_id)->where('is_active', true)->find($riderId)
            ?? throw ValidationException::withMessages(['riderId' => 'Choose one of your staff as the rider.']);

        if ($sale->isCancelled()) {
            throw ValidationException::withMessages(['riderId' => 'This bill is cancelled.']);
        }

        if (Shipment::withoutGlobalScopes()->where('sale_id', $sale->id)->where('status', '!=', ShipmentStatus::Cancelled->value)->exists()) {
            throw ValidationException::withMessages(['riderId' => 'This bill is already out for delivery.']);
        }

        $delivery = $sale->delivery;

        return Shipment::create([
            'shop_id' => $sale->shop_id,
            'courier' => CourierKey::OwnRider,
            'courier_name' => mb_substr($rider->name, 0, 60),
            'rider_id' => $rider->id,
            'sale_id' => $sale->id,
            'reference' => $sale->invoiceNumber(),
            'consignee_name' => mb_substr($delivery?->name ?? 'Customer', 0, 100),
            'consignee_phone' => mb_substr(Shipments::localPhone((string) ($delivery?->phone ?? '')), 0, 20),
            'consignee_address' => mb_substr((string) ($delivery?->address ?? ''), 0, 300),
            'city' => '',
            'city_name' => '',
            'cod_amount' => round($sale->amountDue(), 2),
            'cod_tracked' => true,
            'weight_grams' => 0,
            'pieces' => 1,
            'description' => 'Food delivery',
            'tracking_number' => 'R-'.$sale->id,
            'status' => ShipmentStatus::OutForDelivery,
            'courier_status' => mb_substr('Out with '.$rider->name, 0, 120),
            'events' => [],
            'booked_by' => $userId,
            'booked_at' => now(),
        ]);
    }

    public static function delivered(Shipment $shipment): void
    {
        self::assertRiders($shipment);

        if ($shipment->status !== ShipmentStatus::OutForDelivery) {
            throw ValidationException::withMessages(['shipment' => 'Only a delivery still out can be marked delivered.']);
        }

        $shipment->update(['status' => ShipmentStatus::Delivered, 'courier_status' => 'Delivered', 'delivered_at' => now()]);
    }

    /** Refused or not delivered: back at the shop with no cash. The bill stays for the shop to cancel or deliver again. */
    public static function returned(Shipment $shipment): void
    {
        self::assertRiders($shipment);

        if ($shipment->status !== ShipmentStatus::OutForDelivery) {
            throw ValidationException::withMessages(['shipment' => 'Only a delivery still out can come back.']);
        }

        $shipment->update(['status' => ShipmentStatus::Cancelled, 'courier_status' => 'Came back undelivered', 'cod_tracked' => false]);
    }

    /**
     * Delivered and not yet handed in, for one rider or all.
     *
     * @return Collection<int, Shipment>
     */
    public static function cashWith(int $shopId, ?int $riderId = null): Collection
    {
        return Shipment::withoutGlobalScopes()
            ->with(['sale' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $shopId)
            ->where('courier', CourierKey::OwnRider->value)
            ->when($riderId !== null, fn ($q) => $q->where('rider_id', $riderId))
            ->where('cod_tracked', true)
            ->whereNull('courier_settlement_id')
            ->where('status', ShipmentStatus::Delivered->value)
            ->orderBy('delivered_at')->orderBy('id')
            ->get();
    }

    /**
     * The rider hands in the cash for these deliveries, all into the shop's
     * cash today. What each collected is what was still due on its bill.
     *
     * @param  list<int>  $shipmentIds
     */
    public static function settle(Shop $shop, int $riderId, array $shipmentIds, ?int $userId): CourierSettlement
    {
        $shipments = self::cashWith($shop->id, $riderId)->whereIn('id', array_map('intval', $shipmentIds));

        if ($shipments->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Tick the deliveries whose cash the rider is handing in.']);
        }

        return CourierSettlements::record($shop, CourierKey::OwnRider, $shipments->map(fn (Shipment $shipment) => CourierSettlements::defaultLine($shipment))->values()->all(), [
            'settlement_date' => BatchExpiry::today(),
            'payment_method' => SalePaymentMethod::Cash->value,
            'note' => 'Cash handed in by '.Employee::withoutGlobalScopes()->whereKey($riderId)->value('name'),
        ], $userId);
    }

    protected static function assertRiders(Shipment $shipment): void
    {
        if ($shipment->courier !== CourierKey::OwnRider) {
            throw ValidationException::withMessages(['shipment' => 'That isn\'t one of your riders\' deliveries.']);
        }
    }
}
