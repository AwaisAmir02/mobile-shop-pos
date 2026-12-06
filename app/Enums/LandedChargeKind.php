<?php

namespace App\Enums;

/** What a landed charge on a shipment was for (App\Actions\LandedCosts). */
enum LandedChargeKind: string
{
    case Duty = 'duty';
    case SalesTaxAtImport = 'import_tax';
    case Clearing = 'clearing';
    case Freight = 'freight';
    case Port = 'port';
    case Insurance = 'insurance';
    case BankCharges = 'bank';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Duty => 'Customs duty',
            self::SalesTaxAtImport => 'Taxes at import (not claimed back)',
            self::Clearing => 'Clearing agent',
            self::Freight => 'Freight',
            self::Port => 'Port and terminal charges',
            self::Insurance => 'Marine insurance',
            self::BankCharges => 'LC and bank charges',
            self::Other => 'Other',
        };
    }
}
