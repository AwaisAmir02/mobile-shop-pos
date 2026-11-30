<?php

namespace App\Enums;

/** On the rolls, or left (with the day and reason). A student who left gets no new vouchers or attendance. */
enum StudentStatus: string
{
    case Active = 'active';
    case Left = 'left';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Studying',
            self::Left => 'Left',
        };
    }
}
