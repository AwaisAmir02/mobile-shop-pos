<?php

namespace App\Enums;

/** A food order: open while it is being served, billed once every share is a Sale, or cancelled. */
enum FoodOrderStatus: string
{
    case Open = 'open';
    case Billed = 'billed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Billed => 'Billed',
            self::Cancelled => 'Cancelled',
        };
    }
}
