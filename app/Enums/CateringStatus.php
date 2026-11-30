<?php

namespace App\Enums;

/** A catering event (Food group P2): an enquiry, quoted, confirmed (with a deposit), billed after the event, or cancelled. */
enum CateringStatus: string
{
    case Enquiry = 'enquiry';
    case Quoted = 'quoted';
    case Confirmed = 'confirmed';
    case Billed = 'billed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Enquiry => 'Enquiry',
            self::Quoted => 'Quoted',
            self::Confirmed => 'Confirmed',
            self::Billed => 'Billed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Enquiry, self::Quoted, self::Confirmed], true);
    }
}
