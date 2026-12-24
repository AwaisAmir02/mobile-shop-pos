<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\PickupStatus;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\Pickup;
use App\Models\Shop;
use App\Models\ShipperAccount;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Collecting parcels from shippers (Courier group C2): asked for, given to a rider, collected. */
class Pickups
{
    /** @param  array{customer_id?: mixed, courier_rider_id?: mixed, pickup_date?: ?string, time_window?: ?string, address?: ?string, phone?: ?string, expected_parcels?: mixed, note?: ?string}  $data */
    public static function save(Shop $shop, array $data, ?int $userId, ?Pickup $pickup = null): Pickup
    {
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) ($data['customer_id'] ?? 0));
        $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
        $date = (string) ($data['pickup_date'] ?? '');
        $expected = $data['expected_parcels'] ?? null;
        $expected = $expected === '' ? null : $expected;
        $address = $text('address', 255) ?? ($customer ? ShipperAccount::of($customer)->pickup_address : null);
        $phone = $text('phone', 50) ?? $customer?->phone;

        $errors = array_filter([
            'customer_id' => $customer === null ? 'Choose the shipper.' : null,
            'pickup_date' => ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false ? 'Choose the day.' : ($pickup === null && $date < BatchExpiry::today() ? 'Choose today or a later day.' : null),
            'address' => $address === null ? 'Enter where to collect from.' : null,
            'phone' => $phone !== null && PhoneNumber::normalize($phone) === null ? 'Enter a phone number like 0300 1234567.' : null,
            'expected_parcels' => $expected !== null && (! ctype_digit((string) $expected) || (int) $expected < 1 || (int) $expected > 9999) ? 'Enter how many, or leave it blank.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($pickup !== null && $pickup->status !== PickupStatus::Scheduled) {
            throw ValidationException::withMessages(['customer_id' => 'This pickup is already '.$pickup->status->value.'.']);
        }

        $attributes = [
            'customer_id' => $customer->id, 'courier_rider_id' => self::rider($shop->id, $data['courier_rider_id'] ?? null)?->id, 'pickup_date' => $date, 'time_window' => $text('time_window', 60),
            'address' => $address, 'phone' => $phone, 'expected_parcels' => $expected === null ? null : (int) $expected, 'note' => $text('note', 255),
        ];

        return $pickup
            ? tap($pickup)->update($attributes)
            : Pickup::create($attributes + ['shop_id' => $shop->id, 'branch_id' => BranchContext::current()->recordingBranchIdFor($shop->id), 'user_id' => $userId]);
    }

    /**
     * Collected: the shipper's booked parcels among them are now picked up. A
     * shipper often hands over parcels not booked yet, so the count is its own number.
     *
     * @param  list<int>  $parcelIds
     */
    public static function collect(Pickup $pickup, mixed $count, array $parcelIds, ?int $userId): Pickup
    {
        if ($pickup->status === PickupStatus::Collected) {
            return $pickup;
        }

        if ($pickup->status !== PickupStatus::Scheduled) {
            throw ValidationException::withMessages(['count' => 'This pickup was cancelled.']);
        }

        if (! ctype_digit((string) $count) || (int) $count < 1 || (int) $count > 9999) {
            throw ValidationException::withMessages(['count' => 'How many parcels did you collect?']);
        }

        return DB::transaction(function () use ($pickup, $count, $parcelIds, $userId) {
            $pickup = Pickup::withoutGlobalScopes()->whereKey($pickup->id)->lockForUpdate()->firstOrFail();

            if ($pickup->status === PickupStatus::Collected) {
                return $pickup;
            }

            $parcels = self::ready($pickup)->whereIn('id', $pickup->consignment_id !== null ? [$pickup->consignment_id] : array_map('intval', $parcelIds))->get();

            if ($parcels->count() > (int) $count) {
                throw ValidationException::withMessages(['count' => 'You ticked '.$parcels->count().' parcels, more than you collected.']);
            }

            $parcels->each(fn (Consignment $parcel) => Consignments::move($parcel, ConsignmentStatus::PickedUp, $pickup->rider ? 'By '.$pickup->rider->name() : null, $userId));
            $pickup->update(['status' => PickupStatus::Collected, 'collected_parcels' => (int) $count, 'collected_at' => now()]);

            return $pickup;
        });
    }

    /**
     * The booked parcels a rider can tick at a pickup: the shipper's own, or a
     * reverse pickup's one parcel. A reverse parcel is never among the shipper's:
     * it is at their buyer's door, not theirs.
     */
    public static function ready(Pickup $pickup): Builder
    {
        return Consignment::withoutGlobalScopes()->where('shop_id', $pickup->shop_id)->where('status', ConsignmentStatus::Booked->value)
            ->when($pickup->consignment_id !== null,
                fn ($q) => $q->whereKey($pickup->consignment_id),
                fn ($q) => $q->where('customer_id', $pickup->customer_id)->where('is_reverse', false))
            ->orderBy('id');
    }

    public static function cancel(Pickup $pickup): void
    {
        if ($pickup->status !== PickupStatus::Scheduled) {
            throw ValidationException::withMessages(['pickup' => 'This pickup is already '.$pickup->status->value.'.']);
        }

        $pickup->update(['status' => PickupStatus::Cancelled, 'cancelled_at' => now()]);
    }

    protected static function rider(int $shopId, mixed $id): ?CourierRider
    {
        return blank($id) ? null : (CourierRider::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->find((int) $id) ?? throw ValidationException::withMessages(['courier_rider_id' => 'Choose one of your riders.']));
    }
}
