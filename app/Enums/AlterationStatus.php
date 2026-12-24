<?php

namespace App\Enums;

/** Where an alteration is, from the garment coming in to it going home (App\Actions\Alterations). */
enum AlterationStatus: string
{
    case Received = 'received';
    case Ready = 'ready';
    /** Billed and handed over: only through Alterations::collect. */
    case Collected = 'collected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'In the workshop',
            self::Ready => 'Ready for pickup',
            self::Collected => 'Collected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Received => 'info',
            self::Ready => 'warning',
            self::Collected => 'success',
            self::Cancelled => 'neutral',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Received || $this === self::Ready;
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return [self::Received->value, self::Ready->value];
    }
}
