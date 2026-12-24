<?php

namespace App\Enums;

enum BloodRequestStatus: string
{
    case Open = 'open';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Done => 'All issued',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Done => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
