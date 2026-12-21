<?php

namespace App\Enums;

/** How a parcel on a run sheet ended (App\Models\RunSheetItem). */
enum RunOutcome: string
{
    case Delivered = 'delivered';
    case Failed = 'failed';
    /** Handed back to its shipper. */
    case Returned = 'returned';
    /** Brought back without being tried. */
    case NotTried = 'not_tried';

    public function label(): string
    {
        return match ($this) {
            self::Delivered => 'Delivered',
            self::Failed => 'Not delivered',
            self::Returned => 'Handed back',
            self::NotTried => 'Not tried',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Delivered, self::Returned => 'success',
            self::Failed => 'warning',
            self::NotTried => 'neutral',
        };
    }
}
