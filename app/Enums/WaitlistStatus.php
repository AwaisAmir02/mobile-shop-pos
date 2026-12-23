<?php

namespace App\Enums;

/**
 * A customer waiting for a full time (App\Actions\Waitlist): waiting in line,
 * offered a place that freed up (held for them for a while), booked into it,
 * or gone (the offer ran out, the time passed, or they were taken off).
 */
enum WaitlistStatus: string
{
    case Waiting = 'waiting';
    case Offered = 'offered';
    case Booked = 'booked';
    case Expired = 'expired';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting',
            self::Offered => 'Place offered',
            self::Booked => 'Booked',
            self::Expired => 'Expired',
            self::Removed => 'Removed',
        };
    }

    public function isActive(): bool
    {
        return $this === self::Waiting || $this === self::Offered;
    }

    /** @return list<string> */
    public static function activeValues(): array
    {
        return [self::Waiting->value, self::Offered->value];
    }
}
