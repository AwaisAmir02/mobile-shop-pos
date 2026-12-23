<?php

namespace App\Enums;

/** A laboratory test or an imaging study. */
enum LabKind: string
{
    case Lab = 'lab';
    case Radiology = 'radiology';

    public function label(): string
    {
        return match ($this) {
            self::Lab => 'Lab',
            self::Radiology => 'Radiology',
        };
    }
}
