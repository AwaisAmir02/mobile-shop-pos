<?php

namespace App\Enums;

/** A rider's run sheet (App\Models\RunSheet): out with them, or closed once every parcel on it is accounted for. */
enum RunSheetStatus: string
{
    case Out = 'out';
    case Closed = 'closed';

    public function label(): string
    {
        return $this === self::Out ? 'Out' : 'Closed';
    }

    public function badge(): string
    {
        return $this === self::Out ? 'info' : 'neutral';
    }
}
