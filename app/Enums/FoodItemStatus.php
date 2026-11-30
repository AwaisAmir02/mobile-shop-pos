<?php

namespace App\Enums;

/**
 * A line on a food order. New lines can be changed freely; once sent to the
 * kitchen (on a KOT) a line can only be voided, with a reason, by someone
 * allowed to edit and cancel sales.
 */
enum FoodItemStatus: string
{
    /** P2: ordered by a guest from the table's QR page, waiting for staff to approve it. Not on the bill yet. */
    case Pending = 'pending';
    case New = 'new';
    case Sent = 'sent';
    case Ready = 'ready';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Guest order: waiting for approval',
            self::New => 'Not sent',
            self::Sent => 'In the kitchen',
            self::Ready => 'Ready',
            self::Void => 'Voided',
        };
    }

    /** Still on the bill. */
    public function isBillable(): bool
    {
        return $this !== self::Void && $this !== self::Pending;
    }
}
