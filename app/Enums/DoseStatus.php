<?php

namespace App\Enums;

/** What happened to one dose on the medication record (MAR). */
enum DoseStatus: string
{
    case Given = 'given';
    /** Held on purpose: nil by mouth, BP too low, the doctor said to wait. */
    case Held = 'held';
    case Refused = 'refused';
    /** Not given and not on purpose: out of stock, the patient was away for a scan. */
    case Missed = 'missed';

    public function label(): string
    {
        return match ($this) {
            self::Given => 'Given',
            self::Held => 'Held',
            self::Refused => 'Refused',
            self::Missed => 'Missed',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Given => 'success',
            self::Held => 'info',
            self::Refused, self::Missed => 'warning',
        };
    }

    /** A dose not given needs a word on why. */
    public function needsReason(): bool
    {
        return $this !== self::Given;
    }
}
