<?php

namespace App\Support;

use App\Enums\FoodOrderType;
use App\Enums\SalePaymentMethod;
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
 * - Sales tax: the shop's own rates, nothing more. The card rate applies when
 *   the bill is paid into one of the shop's accounts (card, wallet, QR), the
 *   cash rate otherwise (cash, unpaid, a rider collecting cash). Taxed on the
 *   base plus the service charge. Inclusive: prices already hold the tax, so
 *   it is worked out of them and adds nothing; exclusive: added on top.
 *
 * The authority label (food_tax_authority) is only printed on the bill as
 * the shop's reference. Nothing here is a tax authority's calculation or is
 * reported to one.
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

        if (! $shop->food_tax_enabled) {
            return ['service_charge' => $serviceCharge, 'tax_amount' => 0.0, 'tax_rate' => null, 'tax_inclusive' => false, 'added' => $serviceCharge];
        }

        $rate = self::paidDigitally($paymentMethod, $shopAccountId) ? (float) $shop->food_tax_card_rate : (float) $shop->food_tax_cash_rate;
        $inclusive = (bool) $shop->food_tax_inclusive;
        $taxable = $base + $serviceCharge;
        $tax = $rate <= 0 ? 0.0 : round($inclusive ? $taxable * $rate / (100 + $rate) : $taxable * $rate / 100, 2);

        return [
            'service_charge' => $serviceCharge,
            'tax_amount' => $tax,
            'tax_rate' => $rate,
            'tax_inclusive' => $inclusive,
            'added' => round($serviceCharge + ($inclusive ? 0.0 : $tax), 2),
        ];
    }

    /** Card, wallet or QR: money into one of the shop's accounts. */
    public static function paidDigitally(?string $paymentMethod, ?int $shopAccountId): bool
    {
        return $shopAccountId !== null || $paymentMethod === SalePaymentMethod::Account->value;
    }
}
