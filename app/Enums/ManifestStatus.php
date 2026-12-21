<?php

namespace App\Enums;

/** One trip between two branches (App\Actions\CourierManifests). */
enum ManifestStatus: string
{
    case OnTheWay = 'on_the_way';
    /** Everything on it was scanned in. */
    case Arrived = 'arrived';
    /** Closed at the other end with something missing. */
    case Short = 'short';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::OnTheWay => 'On the way',
            self::Arrived => 'Arrived',
            self::Short => 'Arrived short',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::OnTheWay => 'info',
            self::Arrived => 'success',
            self::Short, self::Cancelled => 'danger',
        };
    }
}
