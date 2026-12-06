<?php

namespace App\Enums;

/** Whether a retainer bills itself (App\Actions\Retainers): only an active one does. An ended one stays for its history. */
enum RetainerStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Paused => 'Paused',
            self::Ended => 'Ended',
        };
    }
}
