<?php

namespace App\Enums;

/** Why a factory's units were rejected (production_rejects). Rejects are scrapped; the good units carry their cost. */
enum RejectReason: string
{
    case Defective = 'defective';
    case Damaged = 'damaged';
    case OutOfSpec = 'out_of_spec';
    case MaterialFault = 'material_fault';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Defective => 'Defective',
            self::Damaged => 'Damaged in handling',
            self::OutOfSpec => 'Out of spec (size, colour, finish)',
            self::MaterialFault => 'Faulty material',
            self::Other => 'Other',
        };
    }
}
