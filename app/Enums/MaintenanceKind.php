<?php

namespace App\Enums;

/** Why a machine was worked on (App\Actions\MaintenanceJobs). */
enum MaintenanceKind: string
{
    case Planned = 'planned';
    case Breakdown = 'breakdown';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Planned',
            self::Breakdown => 'Breakdown',
        };
    }
}
