<?php

namespace App\Enums;

/**
 * Something waiting to go on a family's next fee voucher: a one-off charge
 * (admission, a trip), a late fine, or a concession taken off. The amount is
 * always stored positive; a concession is subtracted.
 */
enum FeeChargeKind: string
{
    case Charge = 'charge';
    case Fine = 'fine';
    case Concession = 'concession';

    public function label(): string
    {
        return match ($this) {
            self::Charge => 'Charge',
            self::Fine => 'Late fine',
            self::Concession => 'Concession',
        };
    }

    public function reduces(): bool
    {
        return $this === self::Concession;
    }
}
