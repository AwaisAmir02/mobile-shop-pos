<?php

namespace App\Enums;

/** Who pays a patient's bill instead of them. */
enum PayerKind: string
{
    case Insurer = 'insurer';
    case Tpa = 'tpa';
    case Corporate = 'corporate';
    case SehatCard = 'sehat_card';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Insurer => 'Insurance company',
            self::Tpa => 'TPA (claims administrator)',
            self::Corporate => 'Company panel',
            self::SehatCard => 'Sehat Card',
            self::Other => 'Other',
        };
    }
}
