<?php

namespace App\Support;

use App\Enums\FoodOrderType;
use App\Models\Shop;

/**
 * The one calculation of a food bill's service charge and sales tax (Food
 * group P1), asked by the billing screen for its preview and by CreateSale
 * when it saves the bill, so the two can't disagree.
 *
 * - The base is what the lines come to after the bill's discount. Delivery
 *   charges are outside it (neither service-charged nor taxed).
 * - Service charge: shops.food_service_charge_percent of the base, only for
 *   the order types the shop listed (food_service_charge_types). Off at 0.
 * - Sales tax: the shop's own rates (App\Support\SalesTax, any shop's since
 *   the Company group), on the base plus the service charge. The card rate
 *   applies when the bill is paid into one of the shop's accounts (card,
 *   wallet, QR), the standard (cash) rate otherwise (cash, unpaid, a rider
 *   collecting cash).
 *
 * Nothing here is a tax authority's calculation or is reported to one.
 */
final class FoodCharges
{
    /**
     * @return array{service_charge: float, tax_amount: float, tax_rate: ?float, tax_inclusive: bool, added: float}
     */
    public static function compute(Shop $shop, FoodOrderType|string|null $orderType, float $base, ?string $paymentMethod, ?int $shopAccountId): array
    {
        $none = ['service_charge' => 0.0, 'tax_amount' => 0.0, 'tax_rate' => null, 'tax_inclusive' => false, 'added' => 0.0];

        if (! $shop->isFood()) {
            return $none;
        }

        $type = $orderType instanceof FoodOrderType ? $orderType : FoodOrderType::tryFrom((string) $orderType);
        $base = round(max(0.0, $base), 2);
        $percent = (float) $shop->food_service_charge_percent;
        $serviceCharge = $type !== null && $percent > 0 && in_array($type->value, $shop->food_service_charge_types ?? [], true)
            ? round($base * $percent / 100, 2)
            : 0.0;

        $tax = SalesTax::compute($shop, $base + $serviceCharge, $paymentMethod, $shopAccountId);

        return [
            'service_charge' => $serviceCharge,
            'tax_amount' => $tax['tax_amount'],
            'tax_rate' => $tax['tax_rate'],
            'tax_inclusive' => $tax['tax_inclusive'],
            'added' => round($serviceCharge + $tax['added'], 2),
        ];
    }
}
