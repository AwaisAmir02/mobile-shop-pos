<?php

namespace App\Enums;

/** A line in a franchise's running account (App\Actions\Franchises). */
enum FranchiseEntryType: string
{
    case Booking = 'booking';
    case Delivery = 'delivery';
    case Payment = 'payment';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Booking => 'Booking share',
            self::Delivery => 'Delivery share',
            self::Payment => 'Paid to them',
            self::Adjustment => 'Correction',
        };
    }

    /** Earned from a parcel; it only goes when that parcel is reopened. */
    public function isShare(): bool
    {
        return $this === self::Booking || $this === self::Delivery;
    }
}
