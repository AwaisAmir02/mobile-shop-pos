<?php

namespace App\Actions;

use App\Models\Consignment;
use App\Models\Customer;
use App\Models\Pickup;
use App\Models\ShipperAccount;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reverse pickups (Courier group): a shipper's buyer sends something back,
 * a return or an exchange, and the courier collects it from the buyer's door
 * and delivers it to the shipper. It is an ordinary parcel the other way
 * round, so everything after the pickup is the usual flow and charge: the
 * buyer is its sender, the shipper its receiver, priced to the shipper's
 * city on the shipper's rate card. A Pickup at the buyer's address, tied to
 * the one parcel, sends the rider there.
 *
 * No cash is collected on it: a refund to the buyer is the shipper's to make.
 */
class ReversePickups
{
    /**
     * @param  array{customer_id?: mixed, buyer_name?: ?string, buyer_phone?: ?string, buyer_address?: ?string, pickup_date?: ?string,
     *     time_window?: ?string, courier_rider_id?: mixed, city_id?: mixed, deliver_to?: ?string, weight_kg?: mixed, pieces?: mixed,
     *     contents?: ?string, reference?: ?string, special_instructions?: ?string}  $data
     */
    public static function book(Shop $shop, array $data, ?int $userId): Consignment
    {
        $shipper = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) ($data['customer_id'] ?? 0));
        $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
        $deliverTo = $text('deliver_to', 500) ?? ($shipper ? ShipperAccount::of($shipper)->pickup_address : null);
        $date = (string) ($data['pickup_date'] ?? '');

        $errors = array_filter([
            'customer_id' => $shipper === null ? 'Choose the shipper it goes back to.' : null,
            'buyer_name' => $text('buyer_name', 120) === null ? 'Who is it collected from?' : null,
            'buyer_phone' => PhoneNumber::normalize($text('buyer_phone', 50)) === null ? 'Enter the buyer\'s phone: the rider calls it.' : null,
            'buyer_address' => $text('buyer_address', 255) === null ? 'Enter where to collect it.' : null,
            'deliver_to' => $deliverTo === null ? 'Enter the shipper\'s address, or save their pickup address on their courier terms.' : null,
            'pickup_date' => ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false || $date < BatchExpiry::today() ? 'Choose today or a later day.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($shop, $data, $shipper, $text, $deliverTo, $date, $userId) {
            $parcel = Consignments::book($shop, [
                'customer_id' => $shipper->id, 'is_reverse' => true,
                'sender_name' => $text('buyer_name', 120), 'sender_phone' => $text('buyer_phone', 50),
                'receiver_name' => $shipper->business_name ?: $shipper->name, 'receiver_phone' => $shipper->phone, 'receiver_address' => $deliverTo,
                'city_id' => $data['city_id'] ?? null, 'weight_kg' => $data['weight_kg'] ?? null, 'pieces' => $data['pieces'] ?? 1, 'cod_amount' => 0,
                'contents' => $text('contents', 255), 'reference' => $text('reference', 60),
                'special_instructions' => $text('special_instructions', 255) ?? 'Reverse pickup from '.$text('buyer_name', 120),
            ], $userId);

            $pickup = Pickups::save($shop, [
                'customer_id' => $shipper->id, 'courier_rider_id' => $data['courier_rider_id'] ?? null, 'pickup_date' => $date,
                'time_window' => $data['time_window'] ?? null, 'address' => $text('buyer_address', 255), 'phone' => $text('buyer_phone', 50),
                'expected_parcels' => 1, 'note' => 'Reverse pickup '.$parcel->tracking_number.' from '.$text('buyer_name', 120),
            ], $userId);
            $pickup->update(['consignment_id' => $parcel->id, 'branch_id' => $parcel->branch_id]);

            return $parcel;
        });
    }

    /** The reverse pickup waiting for a parcel, if there is one still to collect. */
    public static function pickupFor(Consignment $parcel): ?Pickup
    {
        return $parcel->is_reverse ? Pickup::withoutGlobalScopes()->where('consignment_id', $parcel->id)->latest('id')->first() : null;
    }
}
