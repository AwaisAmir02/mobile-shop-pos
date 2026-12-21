<?php

namespace App\Support;

use App\Models\CourierSetting;
use App\Models\RateCard;
use App\Models\RateCardRate;

/**
 * What a parcel costs, worked out in one place for the booking screen's
 * preview, the CSV import and the booking itself:
 *
 * - Weight charged for: the scale weight, or the volumetric weight
 *   (length × width × height ÷ the shop's divisor) when that is more.
 * - Delivery: the zone's price up to half a kilo, up to one kilo, and each
 *   further kilo or part of one.
 * - Fuel: the card's percent of the delivery charge.
 * - COD fee: the card's percent of the COD, never less than its minimum;
 *   nothing on a parcel without COD.
 * - Return: a returned parcel is charged the card's percent of delivery and
 *   fuel instead of them, and no COD fee.
 */
final class CourierCharges
{
    /** @return array{charged_grams: int, delivery_charge: float, fuel_charge: float, cod_fee: float, return_charge: float, total: float}|null null when the card has no price for the zone */
    public static function quote(RateCard $card, int $zoneId, int $weightGrams, ?float $length, ?float $width, ?float $height, float $cod): ?array
    {
        $rate = RateCardRate::withoutGlobalScopes()->where('rate_card_id', $card->id)->where('courier_zone_id', $zoneId)->first();

        if ($rate === null) {
            return null;
        }

        $grams = max($weightGrams, self::volumetricGrams($length, $width, $height, CourierSetting::of($card->shop_id)->volumetric_divisor));
        $delivery = match (true) {
            $grams <= 500 && $rate->half_kg !== null => (float) $rate->half_kg,
            $grams <= 1000 => (float) $rate->one_kg,
            default => (float) $rate->one_kg + ceil(($grams - 1000) / 1000) * (float) $rate->extra_kg,
        };
        $delivery = round($delivery, 2);
        $fuel = round($delivery * (float) $card->fuel_percent / 100, 2);
        $codFee = $cod > 0 ? round(max((float) $card->cod_fee_minimum, $cod * (float) $card->cod_fee_percent / 100), 2) : 0.0;

        return [
            'charged_grams' => $grams,
            'delivery_charge' => $delivery,
            'fuel_charge' => $fuel,
            'cod_fee' => $codFee,
            'return_charge' => round(($delivery + $fuel) * (float) $card->return_percent / 100, 2),
            'total' => round($delivery + $fuel + $codFee, 2),
        ];
    }

    public static function volumetricGrams(?float $length, ?float $width, ?float $height, int $divisor): int
    {
        return $length > 0 && $width > 0 && $height > 0 && $divisor > 0 ? (int) ceil(round($length * $width * $height / $divisor * 1000, 4)) : 0;
    }
}
