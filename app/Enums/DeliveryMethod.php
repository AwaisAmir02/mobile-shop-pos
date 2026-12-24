<?php

namespace App\Enums;

/** How a baby born in the hospital was delivered. */
enum DeliveryMethod: string
{
    case Normal = 'normal';
    /** Forceps or vacuum. */
    case Assisted = 'assisted';
    case Caesarean = 'caesarean';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal delivery',
            self::Assisted => 'Assisted (forceps / vacuum)',
            self::Caesarean => 'Caesarean section',
        };
    }
}
