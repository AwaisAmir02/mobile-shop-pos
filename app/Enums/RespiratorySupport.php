<?php

namespace App\Enums;

/** The breathing support an inpatient is on when their vitals are taken (mostly ICU). */
enum RespiratorySupport: string
{
    case RoomAir = 'room_air';
    case NasalCannula = 'nasal_cannula';
    case FaceMask = 'face_mask';
    /** CPAP or BiPAP. */
    case NonInvasive = 'niv';
    case Ventilator = 'ventilator';

    public function label(): string
    {
        return match ($this) {
            self::RoomAir => 'Room air',
            self::NasalCannula => 'Nasal cannula',
            self::FaceMask => 'Face mask',
            self::NonInvasive => 'CPAP / BiPAP',
            self::Ventilator => 'Ventilator',
        };
    }
}
