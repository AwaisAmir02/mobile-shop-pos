<?php

namespace App\Enums;

/** What happened to an emergency arrival. Waiting until the ER doctor decides. */
enum EmergencyOutcome: string
{
    case Waiting = 'waiting';
    case Discharged = 'discharged';
    case Admitted = 'admitted';
    case Referred = 'referred';
    case Lama = 'lama';
    case Died = 'died';
    case BroughtDead = 'brought_dead';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'In the ER',
            self::Discharged => 'Treated and sent home',
            self::Admitted => 'Admitted',
            self::Referred => 'Referred elsewhere',
            self::Lama => 'Left against medical advice',
            self::Died => 'Died in the ER',
            self::BroughtDead => 'Brought dead',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Waiting => 'warning',
            self::Discharged, self::Admitted => 'success',
            self::Referred, self::Lama => 'info',
            self::Died, self::BroughtDead => 'danger',
        };
    }

    /** A death in the ER goes in the death register too. */
    public function isDeath(): bool
    {
        return in_array($this, [self::Died, self::BroughtDead], true);
    }
}
