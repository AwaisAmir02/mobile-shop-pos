<?php

namespace App\Enums;

/** A branch's cash going to head office (App\Actions\CodRemittances). */
enum RemittanceStatus: string
{
    case Sent = 'sent';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'On its way',
            self::Received => 'Received',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Sent => 'info',
            self::Received => 'success',
            self::Cancelled => 'danger',
        };
    }
}
