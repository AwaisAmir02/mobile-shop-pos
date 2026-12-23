<?php

namespace App\Enums;

/** An admission (IPD). */
enum AdmissionStatus: string
{
    case Admitted = 'admitted';
    case Discharged = 'discharged';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Admitted => 'Admitted',
            self::Discharged => 'Discharged',
            self::Cancelled => 'Cancelled',
        };
    }
}
