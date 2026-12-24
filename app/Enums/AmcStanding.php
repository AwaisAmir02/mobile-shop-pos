<?php

namespace App\Enums;

/** Where a maintenance contract stands today, worked out from its bill, dates and visits used. Only Active covers a job. */
enum AmcStanding: string
{
    case NotBilled = 'not_billed';
    case NotStarted = 'not_started';
    case Active = 'active';
    case UsedUp = 'used_up';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::NotBilled => 'Not billed yet',
            self::NotStarted => 'Not started',
            self::Active => 'Active',
            self::UsedUp => 'Visits used up',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::NotBilled, self::NotStarted => 'warning',
            self::UsedUp, self::Expired, self::Cancelled => 'neutral',
        };
    }
}
