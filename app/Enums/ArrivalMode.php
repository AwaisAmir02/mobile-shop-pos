<?php

namespace App\Enums;

/** How a patient reached the emergency room. */
enum ArrivalMode: string
{
    case WalkIn = 'walk_in';
    case Ambulance = 'ambulance';
    /** Rescue 1122, Edhi or another emergency service. */
    case Rescue = 'rescue';
    case Police = 'police';
    case Referred = 'referred';

    public function label(): string
    {
        return match ($this) {
            self::WalkIn => 'Walked in / brought by family',
            self::Ambulance => 'Own ambulance',
            self::Rescue => 'Rescue 1122 / Edhi',
            self::Police => 'Brought by police',
            self::Referred => 'Referred by another hospital',
        };
    }
}
