<?php

namespace App\Enums;

/** An operation theatre booking. */
enum TheatreStatus: string
{
    case Booked = 'booked';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Booked',
            self::InProgress => 'In theatre',
            self::Done => 'Done',
            self::Cancelled => 'Cancelled',
        };
    }

    /** @return list<string> values that still hold the theatre */
    public static function holdingValues(): array
    {
        return [self::Booked->value, self::InProgress->value];
    }
}
