<?php

namespace App\Enums;

/** The transfusion-transmissible infections every donation is screened for. */
enum TtiMarker: string
{
    case HepatitisB = 'hbsag';
    case HepatitisC = 'hcv';
    case Hiv = 'hiv';
    case Syphilis = 'syphilis';
    case Malaria = 'malaria';

    public function label(): string
    {
        return match ($this) {
            self::HepatitisB => 'HBsAg (hepatitis B)',
            self::HepatitisC => 'Anti-HCV (hepatitis C)',
            self::Hiv => 'HIV 1/2',
            self::Syphilis => 'Syphilis',
            self::Malaria => 'Malaria',
        };
    }
}
