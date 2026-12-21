<?php

namespace App\Actions;

use App\Couriers\BookingRequest;
use App\Couriers\CourierException;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Enums\ShipmentStatus;
use App\Models\Consignment;
use App\Models\ConsignmentForward;
use App\Models\CourierCity;
use App\Models\CourierConnection;
use App\Models\Shop;
use App\Support\PlanLimitGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Parcels for cities a courier doesn't reach, handed on to Leopards or PostEx
 * (Courier group C4) with the courier's own account there: the same
 * connection and providers a shop books its own parcels with (Shipments).
 * The parcel stays ours to its shipper, under our number and our price.
 *
 * The partner says when it is delivered (couriers:refresh asks). It then owes
 * us the COD, which it pays later less its charges (CodDeposits::fromPartner).
 * A parcel it returns is only ours again once someone here has it in hand.
 */
class ParcelForwards
{
    /** How many go in one press: each is a call to the partner. */
    public const MAX = 25;

    /** @return \Illuminate\Support\Collection<int, CourierConnection> */
    public static function connections(int $shopId)
    {
        return CourierConnection::withoutGlobalScopes()->where('shop_id', $shopId)->get()->filter(fn (CourierConnection $connection) => $connection->isActive() && $connection->courier->isAvailable())->values();
    }

    public static function connection(int $shopId, ?CourierKey $courier): ?CourierConnection
    {
        return $courier === null ? null : self::connections($shopId)->first(fn (CourierConnection $connection) => $connection->courier === $courier);
    }

    /** Which partner takes a city, and that partner's own name for it. Asked once per city. */
    public static function setPartner(CourierCity $city, ?string $courier, ?string $partnerCity): CourierCity
    {
        $connection = self::connection($city->shop_id, CourierKey::tryFrom((string) $courier));

        if ($connection === null) {
            throw ValidationException::withMessages(['partnerCourier' => 'Choose a courier you have connected.']);
        }

        $cities = self::cities($connection);

        if (! array_key_exists((string) $partnerCity, $cities)) {
            throw ValidationException::withMessages(['partnerCity' => 'Choose the city from their list.']);
        }

        $city->update(['partner_courier' => $connection->courier, 'partner_city' => (string) $partnerCity, 'partner_city_name' => mb_substr($cities[$partnerCity], 0, 100)]);

        return $city;
    }

    /** @return array<string, string> the partner's own list, value => name */
    public static function cities(CourierConnection $connection): array
    {
        try {
            return $connection->courier->provider()->cities($connection);
        } catch (CourierException $e) {
            throw ValidationException::withMessages(['partnerCourier' => $e->getMessage()]);
        }
    }

    public static function send(Consignment $parcel, ?int $userId): ConsignmentForward
    {
        // Two presses would book it with the partner twice.
        $lock = Cache::lock('parcel-forward:'.$parcel->id, 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is being sent already.']);
        }

        try {
            return self::sendLocked(Consignment::withoutGlobalScopes()->findOrFail($parcel->id), $userId);
        } finally {
            $lock->release();
        }
    }

    protected static function sendLocked(Consignment $parcel, ?int $userId): ConsignmentForward
    {
        if (! $parcel->status->canGoOut() || $parcel->run_sheet_id !== null) {
            throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.']);
        }

        ParcelHubs::assertHere($parcel);
        $city = $parcel->city()->withoutGlobalScopes()->first();

        if ($city?->partner_courier === null) {
            throw ValidationException::withMessages(['parcel' => 'Choose who delivers in '.$parcel->city_name.' first.']);
        }

        $connection = self::connection($parcel->shop_id, $city->partner_courier);

        if ($connection === null) {
            throw ValidationException::withMessages(['parcel' => $city->partner_courier->label().' isn\'t connected any more. Connect it in Settings › Integrations › Couriers.']);
        }

        // Asked before the partner is: a plan at its limit must not leave a booking there that isn't here.
        PlanLimitGuard::check(new ConsignmentForward(['shop_id' => $parcel->shop_id]));

        try {
            $result = $connection->courier->provider()->book($connection, new BookingRequest(
                reference: $parcel->tracking_number,
                consigneeName: $parcel->receiver_name,
                consigneePhone: Shipments::localPhone($parcel->receiver_phone),
                consigneeAddress: $parcel->receiver_address,
                city: $city->partner_city,
                cityName: $city->partner_city_name,
                codAmount: (float) $parcel->cod_amount,
                weightGrams: $parcel->weight_grams,
                pieces: $parcel->pieces,
                description: $parcel->contents ?: 'Parcel',
                instructions: (string) $parcel->special_instructions,
            ));
        } catch (CourierException $e) {
            throw ValidationException::withMessages(['parcel' => $e->getMessage()]);
        }

        // Booked with them now, so it is recorded whatever happens next.
        $forward = ConsignmentForward::create([
            'shop_id' => $parcel->shop_id, 'consignment_id' => $parcel->id, 'courier_connection_id' => $connection->id, 'courier' => $connection->courier,
            'tracking_number' => mb_substr($result->trackingNumber, 0, 60), 'label_url' => $result->labelUrl, 'city_name' => $city->partner_city_name, 'courier_status' => 'Booked', 'user_id' => $userId,
        ]);

        try {
            Consignments::move($parcel, ConsignmentStatus::Forwarded, 'Given to '.$connection->courier->label().', their number '.$forward->tracking_number, $userId, ['forwarded_to' => $connection->courier, 'courier_rider_id' => null]);
        } catch (ValidationException $e) {
            // It went out with a rider in that moment: the partner's booking isn't wanted.
            self::cancelBooking($forward);

            throw $e;
        }

        return $forward;
    }

    /** Before the partner has picked it up: it is at our office again. */
    public static function cancel(ConsignmentForward $forward, ?int $userId): Consignment
    {
        $parcel = $forward->consignment;

        if ($forward->status !== ShipmentStatus::Booked || $parcel->status !== ConsignmentStatus::Forwarded) {
            throw ValidationException::withMessages(['parcel' => $forward->courier->label().' already has this parcel. Ask them to return it instead.']);
        }

        self::cancelBooking($forward);

        return Consignments::move($parcel, ConsignmentStatus::AtOffice, 'Booking with '.$forward->courier->label().' cancelled', $userId, ['forwarded_to' => null]);
    }

    protected static function cancelBooking(ConsignmentForward $forward): void
    {
        try {
            $forward->courier->provider()->cancel($forward->connection, $forward->asShipment());
        } catch (CourierException $e) {
            throw ValidationException::withMessages(['parcel' => $e->getMessage()]);
        }

        $forward->update(['status' => ShipmentStatus::Cancelled, 'courier_status' => 'Cancelled', 'cancelled_at' => now()]);
    }

    /** The partner couldn't deliver it and it is back in our hands: try again, or send it back to its shipper. */
    public static function receiveBack(Consignment $parcel, ?int $userId): Consignment
    {
        self::assertWithPartner($parcel);
        $forward = $parcel->forward;

        return DB::transaction(function () use ($parcel, $forward, $userId) {
            $courier = $parcel->forwarded_to;
            $parcel = Consignments::move($parcel, ConsignmentStatus::AtOffice, 'Back from '.$courier?->label(), $userId, ['forwarded_to' => null, 'attempts' => min(255, $parcel->attempts + 1)]);

            if ($forward !== null && ! $forward->status->isFinal()) {
                $forward->update(['status' => ShipmentStatus::Returned]);
            }

            return $parcel;
        });
    }

    /** Delivered, when the partner's system doesn't tell us: their account was disconnected, or their tracking is stuck. */
    public static function delivered(Consignment $parcel, ?string $receivedBy, ?int $userId): Consignment
    {
        self::assertWithPartner($parcel);
        $forward = $parcel->forward;

        return DB::transaction(function () use ($parcel, $forward, $receivedBy, $userId) {
            $parcel = ParcelDeliveries::byPartner($parcel, $receivedBy, $userId);

            if ($forward !== null && $forward->status !== ShipmentStatus::Delivered) {
                $forward->update(['status' => ShipmentStatus::Delivered]);
            }

            return $parcel;
        });
    }

    /** Asks the partner where it is. Throws CourierException; the reason is kept on the row too. */
    public static function refresh(ConsignmentForward $forward): ConsignmentForward
    {
        if ($forward->connection === null || ! $forward->connection->isActive()) {
            throw new CourierException($forward->courier->label().' isn\'t connected any more.');
        }

        try {
            $result = $forward->courier->provider()->track($forward->connection, $forward->asShipment());
        } catch (CourierException $e) {
            $forward->update(['last_error' => mb_substr($e->getMessage(), 0, 255), 'last_checked_at' => now()]);

            throw $e;
        }

        $forward->update(['status' => $result->status, 'courier_status' => mb_substr($result->courierStatus, 0, 120), 'last_checked_at' => now(), 'last_error' => null]);
        $parcel = $forward->consignment()->first();

        if ($result->status === ShipmentStatus::Delivered && $parcel?->status === ConsignmentStatus::Forwarded) {
            ParcelDeliveries::byPartner($parcel, null, null);
        }

        return $forward;
    }

    /** Every parcel still with a partner, oldest-checked first; one failing doesn't stop the rest. @return array{updated: int, failed: int} */
    public static function refreshOpen(int $limit = 200, ?int $shopId = null): array
    {
        $done = $failed = 0;

        ConsignmentForward::withoutGlobalScopes()
            ->whereNull('cancelled_at')->whereIn('status', array_column(ShipmentStatus::open(), 'value'))
            ->whereIn('consignment_id', Consignment::withoutGlobalScopes()->where('status', ConsignmentStatus::Forwarded->value)->select('id'))
            ->when($shopId, fn ($q) => $q->where('shop_id', $shopId))
            // A closed shop's courier accounts aren't called (App\Enums\ShopStatus).
            ->whereNotIn('shop_id', Shop::closed()->select('id'))
            ->with('connection')->orderBy('last_checked_at')->limit($limit)->get()
            ->each(function (ConsignmentForward $forward) use (&$done, &$failed) {
                try {
                    self::refresh($forward);
                    $done++;
                } catch (Throwable) {
                    $failed++;
                }
            });

        return ['updated' => $done, 'failed' => $failed];
    }

    protected static function assertWithPartner(Consignment $parcel): void
    {
        if ($parcel->status !== ConsignmentStatus::Forwarded) {
            throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.']);
        }
    }
}
