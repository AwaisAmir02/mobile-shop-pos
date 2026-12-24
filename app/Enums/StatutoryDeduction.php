<?php

namespace App\Enums;

/** A deduction the app works out on a payslip (PayrollTax); the line stays editable on the draft. */
enum StatutoryDeduction: string
{
    case IncomeTax = 'income_tax';
    case Eobi = 'eobi';

    /** The name of the shop's deduction type it creates the first time. */
    public function typeName(): string
    {
        return match ($this) {
            self::IncomeTax => 'Income tax withheld',
            self::Eobi => 'EOBI (employee share)',
        };
    }
}
