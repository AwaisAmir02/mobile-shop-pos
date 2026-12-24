<?php

namespace App\Enums;

enum BloodDiscardReason: string
{
    case Expired = 'expired';
    case FailedScreening = 'failed_screening';
    case Damaged = 'damaged';
    case ReturnedLate = 'returned_late';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'Expired',
            self::FailedScreening => 'Failed the screening tests',
            self::Damaged => 'Bag damaged or leaking',
            self::ReturnedLate => 'Returned too late to reuse',
            self::Other => 'Other',
        };
    }
}
