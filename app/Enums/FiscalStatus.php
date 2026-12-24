<?php

namespace App\Enums;

/** Where one bill's report to a tax authority stands. */
enum FiscalStatus: string
{
    /** Waiting to be sent, or to be tried again after the authority couldn't be reached. */
    case Pending = 'pending';
    case Accepted = 'accepted';
    /** The authority, or a check before sending, turned it down: fix what it says and send again. */
    case Rejected = 'rejected';
    /** The authority's system has no way to take it, so the shop records it there by hand. */
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting to send',
            self::Accepted => 'Reported',
            self::Rejected => 'Not accepted',
            self::Manual => 'Record by hand',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Accepted => 'success',
            self::Rejected => 'danger',
            self::Manual => 'neutral',
        };
    }
}
