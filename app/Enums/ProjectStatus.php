<?php

namespace App\Enums;

/** Where an agency's project stands (App\Actions\Projects). Milestones are billed only while it is active. */
enum ProjectStatus: string
{
    case Active = 'active';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }
}
