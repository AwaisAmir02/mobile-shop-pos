<?php

namespace App\Enums;

/** A sterilizer load's check: its indicators read, it passed or failed; only a passed load's packs go out. */
enum CycleResult: string
{
    case Pending = 'pending';
    case Passed = 'passed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Not checked yet',
            self::Passed => 'Passed',
            self::Failed => 'Failed',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Passed => 'success',
            self::Failed => 'danger',
        };
    }
}
