<?php

namespace App\Enums;

/** Which bell schedule a period belongs to. Friday has its own only when the school turns it on. */
enum TimetableSchedule: string
{
    case Weekday = 'weekday';
    case Friday = 'friday';

    public function label(): string
    {
        return match ($this) {
            self::Weekday => 'Monday to Saturday',
            self::Friday => 'Friday',
        };
    }
}
