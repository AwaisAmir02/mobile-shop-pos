<?php

namespace App\Enums;

/**
 * What a teacher's fee share is a percentage of (App\Support\FeeShares), set
 * per school: academies differ, so it is the shop's choice.
 */
enum FeeShareBasis: string
{
    /** What the family was actually billed for the line, after concessions. */
    case AfterConcessions = 'after_concessions';
    /** The full fee, as if no concession had been given. */
    case Gross = 'gross';

    public function label(): string
    {
        return match ($this) {
            self::AfterConcessions => 'After concessions (what the family pays)',
            self::Gross => 'The full fee, before concessions',
        };
    }
}
