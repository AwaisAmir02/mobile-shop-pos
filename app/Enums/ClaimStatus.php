<?php

namespace App\Enums;

/** A panel or insurance claim: tracked here, settled outside the app. */
enum ClaimStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Submitted => 'Submitted',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Paid => 'Paid',
        };
    }

    /** Still waiting on the payer: flagged on the claims list. */
    public function isPending(): bool
    {
        return in_array($this, [self::Draft, self::Submitted, self::Approved], true);
    }
}
