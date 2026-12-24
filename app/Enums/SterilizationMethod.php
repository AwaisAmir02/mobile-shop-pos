<?php

namespace App\Enums;

enum SterilizationMethod: string
{
    case Steam = 'steam';
    case Eto = 'eto';
    case Plasma = 'plasma';
    case DryHeat = 'dry_heat';

    public function label(): string
    {
        return match ($this) {
            self::Steam => 'Steam (autoclave)',
            self::Eto => 'Ethylene oxide (ETO)',
            self::Plasma => 'Hydrogen peroxide plasma',
            self::DryHeat => 'Dry heat',
        };
    }
}
