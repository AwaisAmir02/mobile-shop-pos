<?php

namespace App\Enums;

/** A cake pre-order: booked (with or without a deposit), ready for pickup, collected (billed) or cancelled. */
enum CakeOrderStatus: string
{
    case Booked = 'booked';
    case Ready = 'ready';
    case Collected = 'collected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Booked',
            self::Ready => 'Ready',
            self::Collected => 'Collected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Booked || $this === self::Ready;
    }
}
