<?php

namespace App\Enums;

enum DonationKind: string
{
    case Voluntary = 'voluntary';
    case Replacement = 'replacement';

    public function label(): string
    {
        return match ($this) {
            self::Voluntary => 'Voluntary',
            self::Replacement => 'Replacement (for a patient)',
        };
    }
}
