<?php

namespace App\Support;

use App\Enums\ConsignmentStatus;
use App\Models\Consignment;
use Illuminate\Database\Eloquent\Builder;

/**
 * A courier's receivers with a bad history (Courier group): parcels to the
 * same phone or the same address that came back undelivered, or that the
 * receiver refused at the door, across every shipper the courier carries
 * for. Only the courier's own staff see it; shippers never see each other's
 * receivers. Worked out from the parcels, never stored as a flag.
 *
 * This is not ParcelRefusals: that reads a seller's own Shipments through
 * someone else's courier. A courier's parcels are Consignments, in a shop of
 * its own, so the two never meet.
 *
 * Addresses match only once lower-cased with punctuation and extra spaces
 * taken out ("House 12, Street 4" and "house 12 street 4" are one); two
 * spellings of the same place are not caught.
 */
class ReceiverRisk
{
    /** Shorter than this, an address is too vague to match ("DHA"). */
    public const MIN_ADDRESS = 8;

    public static function addressKey(?string $address, ?string $city): ?string
    {
        $text = mb_strtolower(trim((string) $address.' '.(string) $city));
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return mb_strlen($text) >= self::MIN_ADDRESS ? hash('sha256', $text) : null;
    }

    /**
     * One receiver, as they are typed on a booking.
     *
     * @return array{returned: int, refused: int, phone: bool, address: bool, tracking: list<string>}|null null when nothing is against them
     */
    public static function check(int $shopId, ?string $phone, ?string $address, ?string $city, ?int $exceptId = null): ?array
    {
        $phoneKey = PhoneNumber::normalize($phone);
        $addressKey = self::addressKey($address, $city);

        if ($phoneKey === null && $addressKey === null) {
            return null;
        }

        $bad = self::bad($shopId)
            ->where(fn (Builder $q) => $q->when($phoneKey, fn ($q) => $q->where('receiver_phone_normalized', $phoneKey))
                ->when($addressKey, fn ($q) => $q->orWhere('receiver_address_key', $addressKey)))
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->latest('id')->limit(50)
            ->get(['id', 'tracking_number', 'status', 'refusals', 'receiver_phone_normalized', 'receiver_address_key']);

        if ($bad->isEmpty()) {
            return null;
        }

        return [
            'returned' => $bad->filter(fn (Consignment $p) => self::cameBack($p))->count(),
            'refused' => $bad->filter(fn (Consignment $p) => $p->refusals > 0)->count(),
            'phone' => $phoneKey !== null && $bad->contains('receiver_phone_normalized', $phoneKey),
            'address' => $addressKey !== null && $bad->contains('receiver_address_key', $addressKey),
            'tracking' => $bad->pluck('tracking_number')->take(5)->all(),
        ];
    }

    /**
     * The same for a page of parcels at once (two queries), keyed by parcel
     * id; each parcel's own history is left out of its own flag.
     *
     * @param  iterable<Consignment>  $parcels
     * @return array<int, array{returned: int, refused: int, phone: bool, address: bool}>
     */
    public static function forParcels(int $shopId, iterable $parcels): array
    {
        $parcels = collect($parcels);
        $phones = $parcels->pluck('receiver_phone_normalized')->filter()->unique()->values()->all();
        $addresses = $parcels->pluck('receiver_address_key')->filter()->unique()->values()->all();

        if ($phones === [] && $addresses === []) {
            return [];
        }

        $bad = self::bad($shopId)
            ->where(fn (Builder $q) => $q->whereIn('receiver_phone_normalized', $phones ?: [''])->orWhereIn('receiver_address_key', $addresses ?: ['']))
            ->limit(5000)
            ->get(['id', 'status', 'refusals', 'receiver_phone_normalized', 'receiver_address_key']);
        $flags = [];

        foreach ($parcels as $parcel) {
            $matches = $bad->filter(fn (Consignment $p) => $p->id !== $parcel->id && (
                ($parcel->receiver_phone_normalized !== null && $p->receiver_phone_normalized === $parcel->receiver_phone_normalized)
                || ($parcel->receiver_address_key !== null && $p->receiver_address_key === $parcel->receiver_address_key)));

            if ($matches->isNotEmpty()) {
                $flags[$parcel->id] = [
                    'returned' => $matches->filter(fn (Consignment $p) => self::cameBack($p))->count(),
                    'refused' => $matches->filter(fn (Consignment $p) => $p->refusals > 0)->count(),
                    'phone' => $matches->contains('receiver_phone_normalized', $parcel->receiver_phone_normalized),
                    'address' => $matches->contains('receiver_address_key', $parcel->receiver_address_key),
                ];
            }
        }

        return $flags;
    }

    /** Parcels that count against a receiver: sent back, or refused at least once. A reverse pickup's "receiver" is the shipper, so it never counts. */
    protected static function bad(int $shopId): Builder
    {
        return Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_reverse', false)
            ->where(fn (Builder $q) => $q->whereIn('status', [ConsignmentStatus::Returning->value, ConsignmentStatus::Returned->value])->orWhere('refusals', '>', 0));
    }

    protected static function cameBack(Consignment $parcel): bool
    {
        return in_array($parcel->status, [ConsignmentStatus::Returning, ConsignmentStatus::Returned], true);
    }
}
