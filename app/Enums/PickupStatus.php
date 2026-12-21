<?php

namespace App\Enums;

/** A pickup from a shipper (App\Models\Pickup). */
enum PickupStatus: string
{
    case Scheduled = 'scheduled';
    case Collected = 'collected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function badge(): string
    {
        return match ($this) {
            self::Scheduled => 'info',
            self::Collected => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
