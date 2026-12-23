<?php

namespace App\Enums;

/** Who put a booking on the books: staff at the desk, or the customer on the shop's booking page. */
enum AppointmentSource: string
{
    case Desk = 'desk';
    case Online = 'online';

    public function label(): string
    {
        return match ($this) {
            self::Desk => 'At the desk',
            self::Online => 'Booked online',
        };
    }
}
