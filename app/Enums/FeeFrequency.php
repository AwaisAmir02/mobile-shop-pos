<?php

namespace App\Enums;

/** When a fee head is charged: every month, only in the months chosen, or once when added by hand. */
enum FeeFrequency: string
{
    case Monthly = 'monthly';
    case SetMonths = 'set_months';
    case OneOff = 'one_off';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Every month',
            self::SetMonths => 'In chosen months',
            self::OneOff => 'Once, added by hand',
        };
    }
}
