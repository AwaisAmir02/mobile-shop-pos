<?php

namespace App\Enums;

/**
 * Whether a phone is registered with the PTA, so it works on Pakistani SIMs.
 * The shop records it on the phone when it comes in (product, Stock In,
 * buyback) and the sale line keeps it, so the bill shows what was sold.
 * Nothing is looked up: the shop checks DIRBS itself.
 */
enum PtaStatus: string
{
    case Approved = 'pta';
    case NonPta = 'non_pta';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'PTA approved',
            self::NonPta => 'Non-PTA',
        };
    }

    /** From a form's value, blank for not recorded. */
    public static function fromInput(?string $value): ?self
    {
        return $value === null || $value === '' ? null : self::tryFrom($value);
    }
}
