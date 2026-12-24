<?php

namespace App\Enums;

/** A layaway (App\Actions\Layaways): items held until picked up, or let go. */
enum LayawayStatus: string
{
    case Open = 'open';
    /** Billed and handed over: only through Layaways::pickUp. */
    case Collected = 'collected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Held',
            self::Collected => 'Picked up',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Collected => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
