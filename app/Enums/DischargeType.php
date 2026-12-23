<?php

namespace App\Enums;

/** How a patient left. */
enum DischargeType: string
{
    case Recovered = 'recovered';
    case Lama = 'lama';
    case Referred = 'referred';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::Recovered => 'Discharged',
            self::Lama => 'Left against medical advice',
            self::Referred => 'Referred elsewhere',
            self::Expired => 'Expired',
        };
    }
}
