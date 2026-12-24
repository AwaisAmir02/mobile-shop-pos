<?php

namespace App\Enums;

enum CrossmatchResult: string
{
    case Compatible = 'compatible';
    case Incompatible = 'incompatible';

    public function label(): string
    {
        return match ($this) {
            self::Compatible => 'Compatible',
            self::Incompatible => 'Incompatible',
        };
    }
}
