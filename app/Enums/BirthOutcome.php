<?php

namespace App\Enums;

/** Whether a baby was born alive. A stillbirth stays in the birth register. */
enum BirthOutcome: string
{
    case LiveBirth = 'live';
    case Stillbirth = 'stillbirth';

    public function label(): string
    {
        return match ($this) {
            self::LiveBirth => 'Live birth',
            self::Stillbirth => 'Stillbirth',
        };
    }
}
