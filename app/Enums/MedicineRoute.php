<?php

namespace App\Enums;

/** How an inpatient's medicine is given, as the doctor writes it on the order. */
enum MedicineRoute: string
{
    case Oral = 'oral';
    case Iv = 'iv';
    case IvInfusion = 'iv_infusion';
    case Im = 'im';
    case Sc = 'sc';
    case Sublingual = 'sl';
    case Inhaled = 'inhaled';
    case Topical = 'topical';
    case Rectal = 'rectal';
    case Eye = 'eye';
    case Other = 'other';

    /** The ward's shorthand. */
    public function label(): string
    {
        return match ($this) {
            self::Oral => 'Oral',
            self::Iv => 'IV',
            self::IvInfusion => 'IV infusion',
            self::Im => 'IM',
            self::Sc => 'SC',
            self::Sublingual => 'Sublingual',
            self::Inhaled => 'Inhaled / nebulised',
            self::Topical => 'On the skin',
            self::Rectal => 'Rectal',
            self::Eye => 'Eye / ear drops',
            self::Other => 'Other',
        };
    }
}
