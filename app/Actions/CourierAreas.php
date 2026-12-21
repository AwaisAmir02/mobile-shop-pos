<?php

namespace App\Actions;

use App\Enums\CityDelivery;
use App\Enums\ConsignmentStatus;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\CourierZone;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A courier company's zones and cities (Courier group C0). Every city it
 * takes parcels for sits in one zone, which is what its rate cards price.
 */
class CourierAreas
{
    /** The zones a new courier starts with; it renames, adds or removes them on Courier Setup. */
    public const STARTER_ZONES = ['Within city', 'Nearby cities', 'Other cities'];

    /** Put in the last zone as partner-delivered: a new courier marks its own city and any others its riders reach. */
    public const STARTER_CITIES = ['Bahawalpur', 'Faisalabad', 'Gujranwala', 'Hyderabad', 'Islamabad', 'Karachi', 'Lahore', 'Multan', 'Peshawar', 'Quetta', 'Rawalpindi', 'Sargodha', 'Sialkot', 'Sukkur'];

    public static function createStarters(int $shopId): void
    {
        foreach (self::STARTER_ZONES as $order => $name) {
            $zone = CourierZone::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shopId, 'name' => $name], ['sort_order' => $order + 1]);
        }

        foreach (self::STARTER_CITIES as $city) {
            CourierCity::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shopId, 'name' => $city], ['courier_zone_id' => $zone->id, 'delivery' => CityDelivery::Partner]);
        }
    }

    public static function saveZone(int $shopId, string $name, ?CourierZone $zone = null): CourierZone
    {
        $name = mb_substr(trim($name), 0, 60);

        if ($name === '') {
            throw ValidationException::withMessages(['zoneName' => 'Name the zone, like Within city.']);
        }

        if (CourierZone::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($zone, fn ($q) => $q->whereKeyNot($zone->id))->exists()) {
            throw ValidationException::withMessages(['zoneName' => 'You already have a zone called '.$name.'.']);
        }

        return $zone
            ? tap($zone)->update(['name' => $name])
            : CourierZone::create(['shop_id' => $shopId, 'name' => $name, 'sort_order' => (int) CourierZone::withoutGlobalScopes()->where('shop_id', $shopId)->max('sort_order') + 1]);
    }

    /** Only an empty zone can go: its cities would have no price. */
    public static function removeZone(CourierZone $zone): void
    {
        if ($zone->cities()->exists()) {
            throw ValidationException::withMessages(['zone' => 'Move the cities in '.$zone->name.' to another zone first.']);
        }

        $zone->delete();
    }

    public static function saveCity(int $shopId, string $name, ?int $zoneId, ?string $delivery, bool $active = true, ?CourierCity $city = null, ?int $branchId = null): CourierCity
    {
        $name = mb_substr(trim($name), 0, 80);
        $errors = [];

        if ($name === '') {
            $errors['cityName'] = 'Name the city or area.';
        } elseif (CourierCity::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($city, fn ($q) => $q->whereKeyNot($city->id))->exists()) {
            $errors['cityName'] = $name.' is already on your list.';
        }

        if ($zoneId === null || CourierZone::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($zoneId)->doesntExist()) {
            $errors['cityZone'] = 'Choose its zone.';
        }

        if (CityDelivery::tryFrom((string) $delivery) === null) {
            $errors['cityDelivery'] = 'Choose who delivers there.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // In a network: whose riders take it (Courier Network N1).
        $branchId = $branchId === null ? null : ParcelHubs::branch($shopId, $branchId, 'cityBranch')->id;
        $attributes = ['shop_id' => $shopId, 'courier_zone_id' => $zoneId, 'branch_id' => $branchId, 'name' => $name, 'delivery' => CityDelivery::from($delivery), 'is_active' => $active];

        if ($city === null) {
            return CourierCity::create($attributes);
        }

        $moved = $city->branch_id !== $branchId;
        $city->update($attributes);

        // Parcels already booked for it and not out for delivery go to the new branch too.
        if ($moved) {
            Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->where('courier_city_id', $city->id)
                ->whereIn('status', [ConsignmentStatus::Booked->value, ConsignmentStatus::PickedUp->value, ConsignmentStatus::AtOffice->value, ConsignmentStatus::InTransit->value, ConsignmentStatus::Attempted->value])
                ->update(['destination_branch_id' => $branchId ?? CourierNetwork::headOfficeId($shopId)]);
        }

        return $city;
    }

    /** A pasted list of cities, one per line or separated by commas; names already on the list are skipped. */
    public static function addMany(int $shopId, string $names, ?int $zoneId, ?string $delivery, ?int $branchId = null): int
    {
        $list = collect(preg_split('/[\n,]+/', $names))->map(fn ($name) => trim($name))->filter()->unique(fn ($name) => mb_strtolower($name));

        if ($list->isEmpty()) {
            throw ValidationException::withMessages(['cityName' => 'Name the city or area.']);
        }

        if ($list->count() > 300) {
            throw ValidationException::withMessages(['cityName' => 'Add up to 300 at a time.']);
        }

        // One name goes through saveCity() so it says when it's already there.
        if ($list->count() === 1) {
            self::saveCity($shopId, $list->first(), $zoneId, $delivery, branchId: $branchId);

            return 1;
        }

        $known = CourierCity::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('name')->map(fn ($name) => mb_strtolower($name))->all();

        return DB::transaction(function () use ($list, $known, $shopId, $zoneId, $delivery, $branchId) {
            $added = 0;

            foreach ($list as $name) {
                if (! in_array(mb_strtolower($name), $known, true)) {
                    self::saveCity($shopId, $name, $zoneId, $delivery, branchId: $branchId);
                    $added++;
                }
            }

            return $added;
        });
    }

    /** A city with parcels keeps its row (switched off), so their history still names it. */
    public static function removeCity(CourierCity $city): void
    {
        $city->delete();
    }
}
