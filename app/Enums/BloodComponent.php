<?php

namespace App\Enums;

/** What a blood bag holds, how long it keeps, and its suffix on the unit number. */
enum BloodComponent: string
{
    case WholeBlood = 'whole_blood';
    case PackedCells = 'packed_cells';
    case Ffp = 'ffp';
    case Platelets = 'platelets';
    case Cryo = 'cryo';

    public function label(): string
    {
        return match ($this) {
            self::WholeBlood => 'Whole blood',
            self::PackedCells => 'Packed red cells',
            self::Ffp => 'Fresh frozen plasma',
            self::Platelets => 'Platelets',
            self::Cryo => 'Cryoprecipitate',
        };
    }

    public function short(): string
    {
        return match ($this) {
            self::WholeBlood => 'WB',
            self::PackedCells => 'PRC',
            self::Ffp => 'FFP',
            self::Platelets => 'PLT',
            self::Cryo => 'CRYO',
        };
    }

    /** Days it keeps from collection (CPDA-1 bags; frozen plasma at -18 °C or colder; platelets at 20-24 °C). */
    public function shelfDays(): int
    {
        return match ($this) {
            self::WholeBlood, self::PackedCells => 35,
            self::Ffp, self::Cryo => 365,
            self::Platelets => 5,
        };
    }

    /** Red cells are cross-matched against the patient and matched on Rh; the rest are matched on plasma. */
    public function isRedCells(): bool
    {
        return in_array($this, [self::WholeBlood, self::PackedCells], true);
    }
}
