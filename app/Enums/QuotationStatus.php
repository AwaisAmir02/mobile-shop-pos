<?php

namespace App\Enums;

/**
 * Where a quotation stands (App\Actions\Quotations). Expired isn't stored:
 * an open quotation past its valid-until date reads as expired
 * (Quotation::isExpired) and can still be accepted if the customer agrees.
 */
enum QuotationStatus: string
{
    case Open = 'open';
    /** Accepted: it became a sale, a sales order or a project. */
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Accepted => 'Accepted',
            self::Declined => 'Declined',
            self::Cancelled => 'Cancelled',
        };
    }
}
