<?php

namespace App\Enums;

/** Where a catering event's equipment comes from: the caterer's own, or hired for the day. */
enum CateringEquipmentSource: string
{
    case Own = 'own';
    case Rented = 'rented';

    public function label(): string
    {
        return match ($this) {
            self::Own => 'Our own',
            self::Rented => 'Rented',
        };
    }
}
