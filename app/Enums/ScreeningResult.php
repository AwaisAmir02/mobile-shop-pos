<?php

namespace App\Enums;

/** A donation's infection screening as a whole: its markers are kept encrypted, this is what the bank works by. */
enum ScreeningResult: string
{
    case Pending = 'pending';
    case NonReactive = 'non_reactive';
    case Reactive = 'reactive';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Not screened yet',
            self::NonReactive => 'Cleared',
            self::Reactive => 'Failed',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::NonReactive => 'success',
            self::Reactive => 'danger',
        };
    }
}
