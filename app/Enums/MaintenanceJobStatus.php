<?php

namespace App\Enums;

/** A maintenance job (App\Actions\MaintenanceJobs). */
enum MaintenanceJobStatus: string
{
    case Open = 'open';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Done => 'Done',
            self::Cancelled => 'Cancelled',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Done => 'success',
            self::Cancelled => 'neutral',
        };
    }
}
