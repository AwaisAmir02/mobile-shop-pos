<?php

namespace App\Enums;

/** What the bed board shows, besides occupied (worked out from the open stay). */
enum BedStatus: string
{
    case Free = 'free';
    case Cleaning = 'cleaning';
    case OutOfService = 'out_of_service';

    public function label(): string
    {
        return match ($this) {
            self::Free => 'Free',
            self::Cleaning => 'Being cleaned',
            self::OutOfService => 'Out of service',
        };
    }
}
