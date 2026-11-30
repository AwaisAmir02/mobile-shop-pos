<?php

namespace App\Enums;

/** A table reservation (Food group P2): booked, seated (an order is open at the table), a no-show, or cancelled. */
enum ReservationStatus: string
{
    case Booked = 'booked';
    case Seated = 'seated';
    case NoShow = 'no_show';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Booked',
            self::Seated => 'Seated',
            self::NoShow => 'No-show',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Still holds its table for its time. */
    public function holdsTable(): bool
    {
        return $this === self::Booked || $this === self::Seated;
    }
}
