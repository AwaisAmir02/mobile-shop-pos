<?php

namespace App\Enums;

/** Pending until a voucher bills it; back to pending if that voucher is cancelled or reissued. */
enum FeeChargeStatus: string
{
    case Pending = 'pending';
    case Billed = 'billed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for the next voucher',
            self::Billed => 'On a voucher',
            self::Cancelled => 'Cancelled',
        };
    }
}
