<?php

namespace App\Enums;

/** Optional on a student, for class lists, and on a patient. */
enum Gender: string
{
    case Male = 'male';
    case Female = 'female';

    public function label(): string
    {
        return match ($this) {
            self::Male => 'Boy',
            self::Female => 'Girl',
        };
    }

    /** For an adult: a patient's record. */
    public function personLabel(): string
    {
        return match ($this) {
            self::Male => 'Male',
            self::Female => 'Female',
        };
    }
}
