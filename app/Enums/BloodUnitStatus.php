<?php

namespace App\Enums;

/** Where a bag of blood stands: waiting for its tests, on the shelf, cross-matched for a patient, given out, or thrown away. */
enum BloodUnitStatus: string
{
    case Quarantine = 'quarantine';
    case Available = 'available';
    case Reserved = 'reserved';
    case Issued = 'issued';
    case Discarded = 'discarded';

    public function label(): string
    {
        return match ($this) {
            self::Quarantine => 'Awaiting tests',
            self::Available => 'Available',
            self::Reserved => 'Cross-matched',
            self::Issued => 'Issued',
            self::Discarded => 'Discarded',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Quarantine => 'warning',
            self::Available => 'success',
            self::Reserved => 'info',
            self::Issued => 'neutral',
            self::Discarded => 'danger',
        };
    }
}
