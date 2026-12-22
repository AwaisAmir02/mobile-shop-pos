<?php

namespace App\Enums;

/** Where an inspection stands (App\Actions\Inspections). */
enum InspectionStatus: string
{
    case Awaiting = 'awaiting';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Awaiting => 'Awaiting inspection',
            self::Done => 'Inspected',
            self::Cancelled => 'Cancelled',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Awaiting => 'warning',
            self::Done => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
