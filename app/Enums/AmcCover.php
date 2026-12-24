<?php

namespace App\Enums;

/** What a maintenance contract pays for on a job raised under it. Anything not covered is charged as usual. */
enum AmcCover: string
{
    case Labour = 'labour';
    case Visit = 'visit';
    case Parts = 'parts';

    public function label(): string
    {
        return match ($this) {
            self::Labour => 'Labour',
            self::Visit => 'Site visit charge',
            self::Parts => 'Parts',
        };
    }
}
