<?php

namespace App\Enums;

/** Whether a meal plan still delivers and bills (App\Actions\MealPlans). Days off are skips, not a status. */
enum MealPlanStatus: string
{
    case Active = 'active';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Ended => 'Ended',
        };
    }
}
