<?php

namespace App\Enums;

/** Optional on a student, for class lists. */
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
}
