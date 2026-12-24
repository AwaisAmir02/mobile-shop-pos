<?php

namespace App\Enums;

/** How soon a request is needed; only an emergency may be released before the cross-match, on a doctor's word. */
enum BloodRequestUrgency: string
{
    case Routine = 'routine';
    case Urgent = 'urgent';
    case Emergency = 'emergency';

    public function label(): string
    {
        return match ($this) {
            self::Routine => 'Routine',
            self::Urgent => 'Urgent',
            self::Emergency => 'Emergency',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Routine => 'neutral',
            self::Urgent => 'warning',
            self::Emergency => 'danger',
        };
    }
}
