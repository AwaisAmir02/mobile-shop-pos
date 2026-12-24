<?php

namespace App\Actions;

use App\Enums\Province;
use App\Models\Shop;
use Illuminate\Validation\ValidationException;

/**
 * The shop's own sales tax settings (App\Support\SalesTax), saved from
 * Settings > Sales tax, and from Food Setup for a food business. One place
 * checks them, so the two screens can't drift apart.
 *
 * Rates are the shop's own, 0 to 50%. The card rate is the rate when a bill
 * is paid into one of the shop's accounts; left out, it is the standard
 * rate. The NTN and STRN are printed on the shop's invoices as its own
 * reference; nothing checks them with FBR.
 */
class SalesTaxSettings
{
    /**
     * @param  array{enabled?: mixed, rate?: mixed, card_rate?: mixed, inclusive?: mixed, authority?: mixed}  $settings  card_rate null = the same as rate
     * @param  array{rate?: string, card_rate?: string}  $errorKeys  the screen's field names, for the messages
     * @return array{sales_tax_enabled: bool, sales_tax_rate: float, sales_tax_card_rate: float, sales_tax_inclusive: bool, sales_tax_authority: ?string}
     */
    public static function columns(array $settings, array $errorKeys = []): array
    {
        $rateKey = $errorKeys['rate'] ?? 'taxRate';
        $cardKey = $errorKeys['card_rate'] ?? 'taxCardRate';
        $rate = self::percent($settings['rate'] ?? 0, $rateKey);
        $cardRate = array_key_exists('card_rate', $settings) && $settings['card_rate'] !== null ? self::percent($settings['card_rate'], $cardKey) : $rate;
        $enabled = (bool) ($settings['enabled'] ?? false);

        if ($enabled && $rate == 0.0 && $cardRate == 0.0) {
            throw ValidationException::withMessages([$rateKey => 'Enter your tax rate, or switch sales tax off.']);
        }

        return [
            'sales_tax_enabled' => $enabled,
            'sales_tax_rate' => $rate,
            'sales_tax_card_rate' => $cardRate,
            'sales_tax_inclusive' => (bool) ($settings['inclusive'] ?? false),
            'sales_tax_authority' => filled($settings['authority'] ?? null) ? mb_substr(trim((string) $settings['authority']), 0, 60) : null,
        ];
    }

    /** Settings > Sales tax: the rates, the NTN and STRN printed on invoices, and the shop's province. */
    public static function save(Shop $shop, array $settings, ?string $ntn, ?string $strn, ?string $province = null): void
    {
        $columns = self::columns($settings);

        foreach (['ntn' => $ntn, 'strn' => $strn] as $field => $value) {
            if (mb_strlen(trim((string) $value)) > 30) {
                throw ValidationException::withMessages([$field => 'Keep it to 30 characters.']);
            }
        }

        if (filled($province) && Province::tryFrom($province) === null) {
            throw ValidationException::withMessages(['province' => 'Choose the province from the list.']);
        }

        $shop->update($columns + [
            'ntn' => filled($ntn) ? trim($ntn) : null,
            'strn' => filled($strn) ? trim($strn) : null,
            'province' => filled($province) ? $province : null,
        ]);
    }

    protected static function percent(mixed $value, string $key): float
    {
        if ($value === '' || $value === null) {
            return 0.0;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 50) {
            throw ValidationException::withMessages([$key => 'Enter a percentage from 0 to 50.']);
        }

        return round((float) $value, 2);
    }
}
