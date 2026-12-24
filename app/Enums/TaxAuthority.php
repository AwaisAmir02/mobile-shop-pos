<?php

namespace App\Enums;

/** A sales tax authority whose fiscal invoice number a bill may carry. */
enum TaxAuthority: string
{
    case Fbr = 'fbr';
    case Pra = 'pra';
    case Srb = 'srb';
    case Kpra = 'kpra';
    case Bra = 'bra';

    public function label(): string
    {
        return match ($this) {
            self::Fbr => 'FBR',
            self::Pra => 'PRA',
            self::Srb => 'SRB',
            self::Kpra => 'KPRA',
            self::Bra => 'BRA',
        };
    }
}
