<?php

namespace App\Actions;

use App\Models\CourierZone;
use App\Models\RateCard;
use App\Models\RateCardRate;
use App\Models\ShipperAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A courier's rate cards (Courier group C1). The first card made is the
 * default; a shipper with an agreed price has their own card on their terms.
 * Changing a card changes parcels booked from then on, never those already
 * booked.
 */
class RateCards
{
    /**
     * @param  array{name?: ?string, fuel_percent?: mixed, cod_fee_percent?: mixed, cod_fee_minimum?: mixed, return_percent?: mixed, is_default?: bool}  $data
     * @param  array<int|string, array{half_kg?: mixed, one_kg?: mixed, extra_kg?: mixed}>  $rates  by zone id; a zone left blank isn't priced, so parcels to it can't be booked on this card
     */
    public static function save(int $shopId, array $data, array $rates, ?RateCard $card = null): RateCard
    {
        $errors = [];
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 80);

        if ($name === '') {
            $errors['name'] = 'Name the card, like Standard or Ali Traders.';
        } elseif (RateCard::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($card, fn ($q) => $q->whereKeyNot($card->id))->exists()) {
            $errors['name'] = 'You already have a card called '.$name.'.';
        }

        $numbers = [];

        foreach (['fuel_percent' => [0, 100, 'a percentage from 0 to 100'], 'cod_fee_percent' => [0, 100, 'a percentage from 0 to 100'], 'cod_fee_minimum' => [0, 100000, 'an amount, or 0 for none'], 'return_percent' => [0, 200, 'a percentage from 0 to 200']] as $field => [$min, $max, $what]) {
            $value = $data[$field] ?? null;
            $value = $value === null || $value === '' ? ($field === 'return_percent' ? 100 : 0) : $value;

            if (! is_numeric($value) || (float) $value < $min || (float) $value > $max) {
                $errors[$field] = 'Enter '.$what.'.';
            }

            $numbers[$field] = $value;
        }

        $zones = CourierZone::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('name', 'id');
        $rows = [];

        foreach ($zones as $zoneId => $zoneName) {
            $row = array_map(fn ($value) => $value === null || trim((string) $value) === '' ? null : trim((string) $value), array_merge(['half_kg' => null, 'one_kg' => null, 'extra_kg' => null], $rates[$zoneId] ?? []));

            if (array_filter($row, fn ($value) => $value !== null) === []) {
                continue;
            }

            foreach ($row as $value) {
                if ($value !== null && (! is_numeric($value) || (float) $value < 0 || (float) $value > 1000000)) {
                    $errors['rates.'.$zoneId] = 'Enter amounts for '.$zoneName.'.';
                }
            }

            if ($row['one_kg'] === null || $row['extra_kg'] === null) {
                $errors['rates.'.$zoneId] = 'Give '.$zoneName.' both its 1 kg price and its price per extra kg.';
            }

            $rows[$zoneId] = $row;
        }

        if ($rows === [] && $errors === []) {
            $errors['rates'] = 'Price at least one zone.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($shopId, $data, $name, $numbers, $rows, $card) {
            $hasDefault = RateCard::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_default', true)->when($card, fn ($q) => $q->whereKeyNot($card->id))->exists();
            $default = (bool) ($data['is_default'] ?? false) || ! $hasDefault;

            if ($default) {
                RateCard::withoutGlobalScopes()->where('shop_id', $shopId)->update(['is_default' => false]);
            }

            $card ??= new RateCard(['shop_id' => $shopId]);
            $card->fill(['name' => $name, 'is_default' => $default, 'is_active' => true] + $numbers)->save();

            RateCardRate::withoutGlobalScopes()->where('rate_card_id', $card->id)->whereNotIn('courier_zone_id', array_keys($rows))->delete();

            foreach ($rows as $zoneId => $row) {
                RateCardRate::withoutGlobalScopes()->updateOrCreate(['rate_card_id' => $card->id, 'courier_zone_id' => $zoneId], $row + ['shop_id' => $shopId]);
            }

            return $card->fresh();
        });
    }

    public static function delete(RateCard $card): void
    {
        if ($card->is_default) {
            throw ValidationException::withMessages(['card' => 'This is your default card. Make another one the default first.']);
        }

        if (ShipperAccount::withoutGlobalScopes()->where('rate_card_id', $card->id)->exists()) {
            throw ValidationException::withMessages(['card' => 'A shipper is on this card. Give them another one first.']);
        }

        $card->delete();
    }

    /** The card a shipper is charged by: their own, else the shop's default. Null before it has any. */
    public static function for(int $shopId, ?int $customerId): ?RateCard
    {
        $own = $customerId === null ? null : ShipperAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where('customer_id', $customerId)->value('rate_card_id');

        return ($own !== null ? RateCard::withoutGlobalScopes()->find($own) : null)
            ?? RateCard::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_default', true)->first();
    }
}
