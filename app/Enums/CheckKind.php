<?php

namespace App\Enums;

/** How an inspection check is answered. */
enum CheckKind: string
{
    case PassFail = 'pass_fail';
    case Measure = 'measure';

    public function label(): string
    {
        return match ($this) {
            self::PassFail => 'Pass or fail',
            self::Measure => 'Measured, within limits',
        };
    }
}
