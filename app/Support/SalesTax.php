<?php

namespace App\Support;

use App\Enums\SalePaymentMethod;
use App\Models\Shop;

/**
 * The one calculation of the sales tax on a bill, at the shop's own rates
 * (Company group P1, generalised from the Food group's): asked by every
 * screen that previews a taxed bill and by CreateSale when it saves one, so
 * the two can't disagree. FoodCharges asks it for a food bill's tax.
 *
 * - Settings: shops.sales_tax_enabled, sales_tax_rate (the standard rate,
 *   also the cash rate), sales_tax_card_rate (used when the bill is paid
 *   into one of the shop's accounts: card, wallet, QR; the same as the
 *   standard rate unless the shop set a different one), sales_tax_inclusive.
 * - Inclusive: prices already hold the tax, so it is worked out of them
 *   and adds nothing; exclusive: added on top.
 * - The authority label and the shop's NTN / STRN are only printed on the
 *   bill as the shop's own reference.
 *
 * Nothing here is a tax authority's calculation. A shop connected to one
 * reports the bill as charged (App\Actions\FiscalReporting); the rates
 * it would suggest are only copied in here by the shop (App\Fiscal\TaxRules).
 */
final class SalesTax
{
    /** @return array{tax_amount: float, tax_rate: ?float, tax_inclusive: bool, added: float} */
    public static function none(): array
    {
        return ['tax_amount' => 0.0, 'tax_rate' => null, 'tax_inclusive' => false, 'added' => 0.0];
    }

    /**
     * The tax on $taxable (what the lines come to after discounts, plus any
     * charge the shop taxes, like a food bill's service charge).
     *
     * @return array{tax_amount: float, tax_rate: ?float, tax_inclusive: bool, added: float}
     */
    public static function compute(Shop $shop, float $taxable, ?string $paymentMethod, ?int $shopAccountId): array
    {
        if (! $shop->sales_tax_enabled) {
            return self::none();
        }

        $rate = self::paidDigitally($paymentMethod, $shopAccountId) ? (float) $shop->sales_tax_card_rate : (float) $shop->sales_tax_rate;
        $inclusive = (bool) $shop->sales_tax_inclusive;
        $taxable = round(max(0.0, $taxable), 2);
        $tax = $rate <= 0 ? 0.0 : round($inclusive ? $taxable * $rate / (100 + $rate) : $taxable * $rate / 100, 2);

        return [
            'tax_amount' => $tax,
            'tax_rate' => $rate,
            'tax_inclusive' => $inclusive,
            'added' => $inclusive ? 0.0 : $tax,
        ];
    }

    /** Card, wallet or QR: money into one of the shop's accounts. */
    public static function paidDigitally(?string $paymentMethod, ?int $shopAccountId): bool
    {
        return $shopAccountId !== null || $paymentMethod === SalePaymentMethod::Account->value;
    }

    /** "Sales tax 18%", "Sales tax 18% (included)", with the shop's authority label when it set one. */
    public static function label(Shop $shop, ?float $rate, bool $inclusive): string
    {
        $text = 'Sales tax'.($rate !== null ? ' '.rtrim(rtrim(number_format($rate, 2), '0'), '.').'%' : '').($inclusive ? ' (included)' : '');

        return filled($shop->sales_tax_authority) ? $text.' - '.$shop->sales_tax_authority : $text;
    }
}
