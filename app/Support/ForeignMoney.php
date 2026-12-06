<?php

namespace App\Support;

use App\Enums\Currency;
use Illuminate\Validation\ValidationException;

/**
 * The one rule for foreign money (Company group P2): an amount in a foreign
 * currency is booked in rupees at a rate typed in for the day. A purchase
 * order and a project or retainer carry a currency and a rate; their bills
 * are booked in rupees with the foreign total kept beside them; a payment in
 * the currency settles that much at the bill's booked rate and the rupees
 * that moved over or under that are an exchange difference
 * (App\Actions\ForeignPayments).
 */
class ForeignMoney
{
    /** The currency chosen, or null for rupees. */
    public static function currency(mixed $code, string $key = 'currency'): ?Currency
    {
        if (blank($code) || $code === 'PKR') {
            return null;
        }

        return Currency::tryFrom((string) $code) ?? throw ValidationException::withMessages([$key => 'Choose a currency from the list.']);
    }

    /** A rate checked: rupees for one unit of the currency. */
    public static function rate(mixed $rate, string $key = 'exchangeRate'): float
    {
        if (! is_numeric($rate) || (float) $rate <= 0 || (float) $rate > 100000) {
            throw ValidationException::withMessages([$key => 'Enter the exchange rate: rupees for one unit of the currency.']);
        }

        return round((float) $rate, 4);
    }

    public static function toRupees(float|string $amount, float|string $rate): float
    {
        return round((float) $amount * (float) $rate, 2);
    }
}
