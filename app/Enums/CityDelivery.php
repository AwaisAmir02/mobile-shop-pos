<?php

namespace App\Enums;

/** Who delivers in a courier's city: its own riders, or a partner courier it forwards the parcel to (CourierTool::Forwarding). */
enum CityDelivery: string
{
    case Own = 'own';
    case Partner = 'partner';

    public function label(): string
    {
        return match ($this) {
            self::Own => 'Our own riders',
            self::Partner => 'Forward to Leopards or PostEx',
        };
    }
}
