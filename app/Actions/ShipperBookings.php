<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Exceptions\UsageLimitReached;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\Shop;
use App\Support\CourierCharges;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A shipper booking for itself (Courier Network N3): from its own system by
 * the API, or from an online seller's HisabOKitab account
 * (Couriers\Providers\NetworkCourierProvider). Both come through here, so
 * the two can't behave differently. Runs inside the courier's ApiShopContext.
 */
class ShipperBookings
{
    /** Parcels in one API request. */
    public const MAX = 100;

    /** @return Collection<string, string> name in small letters => name */
    public static function cities(Customer $shipper): Collection
    {
        return CourierCity::withoutGlobalScopes()->where('shop_id', $shipper->shop_id)->where('is_active', true)->orderBy('name')->pluck('name');
    }

    /**
     * Books one parcel. The shipper's own reference is what makes asking
     * twice safe: the second time gets the first parcel back.
     *
     * @param  array<string, mixed>  $data  Consignments::book()'s, with city by name
     * @return array{0: Consignment, 1: bool} the parcel, and whether this call booked it
     */
    public static function book(Customer $shipper, array $data): array
    {
        $reference = trim((string) (is_scalar($data['reference'] ?? null) ? $data['reference'] : ''));

        if ($reference === '' || mb_strlen($reference) > 60) {
            throw ValidationException::withMessages(['reference' => 'Send your own number for the parcel, up to 60 characters.']);
        }

        if (($existing = self::booked($shipper, $reference)) !== null) {
            return [$existing, false];
        }

        $data = array_filter($data, fn ($value) => is_scalar($value) || $value === null);
        $parcel = [
            'customer_id' => $shipper->id, 'city_id' => self::cityId($shipper, (string) ($data['city'] ?? '')), 'reference' => $reference, 'api_reference' => $reference,
        ] + array_intersect_key($data, array_flip(['receiver_name', 'receiver_phone', 'receiver_address', 'contents', 'pieces', 'weight_kg', 'length_cm', 'width_cm', 'height_cm', 'cod_amount', 'special_instructions']));

        try {
            return [Consignments::book(Shop::findOrFail($shipper->shop_id), $parcel, null), true];
        } catch (UniqueConstraintViolationException $e) {
            // The same request arrived twice at once.
            return [self::booked($shipper, $reference) ?? throw $e, false];
        } catch (UsageLimitReached) {
            // The courier's plan is its own business, not its shipper's.
            throw ValidationException::withMessages(['parcel' => 'The courier can\'t take more bookings online right now. Contact them.']);
        }
    }

    public static function booked(Customer $shipper, string $reference): ?Consignment
    {
        return Consignment::withoutGlobalScopes()->where('customer_id', $shipper->id)->where('api_reference', $reference)->first();
    }

    /** One of this shipper's own parcels, or null. */
    public static function find(Customer $shipper, string $tracking): ?Consignment
    {
        $parcel = Consignments::find($shipper->shop_id, $tracking);

        return $parcel?->customer_id === $shipper->id ? $parcel : null;
    }

    /** Until the courier has collected it. */
    public static function cancel(Consignment $parcel): Consignment
    {
        if ($parcel->status !== ConsignmentStatus::Booked) {
            throw ValidationException::withMessages(['parcel' => 'The courier already has this parcel. Ask them to return it.']);
        }

        return Consignments::cancel($parcel, null, 'Cancelled by the shipper');
    }

    /** What a parcel would cost on this shipper's own rates, before sales tax. @return array{delivery: float, fuel: float, cod_fee: float, total: float, return: float} */
    public static function quote(Customer $shipper, string $city, mixed $weightKg, mixed $cod): array
    {
        $cityId = self::cityId($shipper, $city);

        if (! is_numeric($weightKg) || (float) $weightKg <= 0 || (float) $weightKg * 1000 > Consignments::MAX_GRAMS) {
            throw ValidationException::withMessages(['weight_kg' => 'Enter the weight in kg, like 0.5.']);
        }

        $cod = filled($cod) ? $cod : 0;

        if (! is_numeric($cod) || (float) $cod < 0 || (float) $cod > Consignments::MAX_COD) {
            throw ValidationException::withMessages(['cod_amount' => 'Enter the cash to collect, or 0.']);
        }

        $card = RateCards::for($shipper->shop_id, $shipper->id);
        $quote = $card instanceof RateCard ? CourierCharges::quote($card, CourierCity::withoutGlobalScopes()->whereKey($cityId)->value('courier_zone_id'), (int) round((float) $weightKg * 1000), null, null, null, (float) $cod) : null;

        if ($quote === null) {
            throw ValidationException::withMessages(['city' => 'The courier has no price for this city yet.']);
        }

        return ['delivery' => (float) $quote['delivery_charge'], 'fuel' => (float) $quote['fuel_charge'], 'cod_fee' => (float) $quote['cod_fee'], 'total' => round((float) $quote['delivery_charge'] + (float) $quote['fuel_charge'] + (float) $quote['cod_fee'], 2), 'return' => (float) $quote['return_charge']];
    }

    protected static function cityId(Customer $shipper, string $name): int
    {
        // MySQL compares names without caring about capitals.
        return CourierCity::withoutGlobalScopes()->where('shop_id', $shipper->shop_id)->where('is_active', true)->where('name', trim(preg_replace('/\s+/', ' ', $name)))->value('id')
            ?? throw ValidationException::withMessages(['city' => 'The courier doesn\'t deliver to "'.mb_substr($name, 0, 60).'". Use a name from its city list.']);
    }
}
