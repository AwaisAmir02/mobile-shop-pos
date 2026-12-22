<?php

namespace App\Enums;

/** Where a stock count stands (App\Actions\StockCounts). */
enum StockCountStatus: string
{
    case Open = 'open';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Counting',
            self::Posted => 'Posted',
            self::Cancelled => 'Cancelled',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Posted => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
