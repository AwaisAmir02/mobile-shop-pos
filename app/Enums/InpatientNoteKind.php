<?php

namespace App\Enums;

/** Who wrote a dated note on an admission's chart. */
enum InpatientNoteKind: string
{
    /** The doctor's daily progress note or ward round. */
    case Doctor = 'doctor';
    case Nursing = 'nursing';

    public function label(): string
    {
        return match ($this) {
            self::Doctor => 'Doctor\'s note',
            self::Nursing => 'Nursing note',
        };
    }
}
