<?php

namespace App\Enums;

/** How a shipper pays a courier's charges (App\Models\ShipperAccount). */
enum ShipperBilling: string
{
    case Cod = 'cod';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Cod => 'Taken off their COD',
            self::Monthly => 'Billed monthly',
        };
    }
}
