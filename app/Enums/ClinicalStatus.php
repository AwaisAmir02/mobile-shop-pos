<?php

namespace App\Enums;

/** A visit note or prescription: open while it is written, signed once final (changes after that are amendments). */
enum ClinicalStatus: string
{
    case Open = 'open';
    case Signed = 'signed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Signed => 'Signed',
        };
    }
}
