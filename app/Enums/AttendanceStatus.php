<?php

namespace App\Enums;

/** A student's mark for one day. Only Absent sends the parent an alert. */
enum AttendanceStatus: string
{
    case Present = 'present';
    case Absent = 'absent';
    case Late = 'late';
    case Leave = 'leave';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'Present',
            self::Absent => 'Absent',
            self::Late => 'Late',
            self::Leave => 'Leave',
        };
    }

    /** One letter for the register grid. */
    public function letter(): string
    {
        return match ($this) {
            self::Present => 'P',
            self::Absent => 'A',
            self::Late => 'L',
            self::Leave => 'Lv',
        };
    }

    /** Counted as a day at school. */
    public function attended(): bool
    {
        return $this === self::Present || $this === self::Late;
    }
}
