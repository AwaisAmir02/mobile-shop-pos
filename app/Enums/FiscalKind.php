<?php

namespace App\Enums;

/** A bill reported to a tax authority, or the reversal sent when it is cancelled. */
enum FiscalKind: string
{
    case Invoice = 'invoice';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::Invoice => 'Invoice',
            self::Reversal => 'Cancellation',
        };
    }
}
