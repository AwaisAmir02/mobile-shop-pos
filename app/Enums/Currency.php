<?php

namespace App\Enums;

/**
 * The foreign currencies a purchase order or an export bill can be in (Company
 * group P2). Rupees are the books' currency and are never one of these: a
 * foreign bill is booked in rupees at the rate on the day, and that rate is
 * typed in, never fetched.
 */
enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
    case GBP = 'GBP';
    case AED = 'AED';
    case CNY = 'CNY';
    case SAR = 'SAR';

    public function label(): string
    {
        return match ($this) {
            self::USD => 'US dollar (USD)',
            self::EUR => 'Euro (EUR)',
            self::GBP => 'British pound (GBP)',
            self::AED => 'UAE dirham (AED)',
            self::CNY => 'Chinese yuan (CNY)',
            self::SAR => 'Saudi riyal (SAR)',
        };
    }

    /** "USD 1,250.00". */
    public function format(float|string|null $amount): string
    {
        return $this->value.' '.number_format((float) $amount, 2);
    }

    /** @return array<string, string> code => label, for a select */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $c) => [$c->value => $c->label()])->all();
    }
}
