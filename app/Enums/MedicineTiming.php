<?php

namespace App\Enums;

/** When a prescribed medicine is taken against meals, in English and Roman Urdu for the printed prescription. */
enum MedicineTiming: string
{
    case BeforeMeal = 'before_meal';
    case AfterMeal = 'after_meal';
    case WithMeal = 'with_meal';
    case EmptyStomach = 'empty';

    public function label(): string
    {
        return $this->english();
    }

    public function english(): string
    {
        return match ($this) {
            self::BeforeMeal => 'Before meals',
            self::AfterMeal => 'After meals',
            self::WithMeal => 'With meals',
            self::EmptyStomach => 'On an empty stomach',
        };
    }

    public function urdu(): string
    {
        return match ($this) {
            self::BeforeMeal => 'Khanay se pehlay',
            self::AfterMeal => 'Khanay ke baad',
            self::WithMeal => 'Khanay ke saath',
            self::EmptyStomach => 'Khaali pait',
        };
    }
}
