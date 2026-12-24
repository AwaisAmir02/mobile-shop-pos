<?php

namespace App\Enums;

/** When a job card photo was taken: as it came in, as it went out, or of damage found. */
enum JobPhotoStage: string
{
    case Before = 'before';
    case After = 'after';
    case Damage = 'damage';

    public function label(): string
    {
        return match ($this) {
            self::Before => 'Before',
            self::After => 'After',
            self::Damage => 'Damage',
        };
    }
}
