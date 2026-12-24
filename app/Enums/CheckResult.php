<?php

namespace App\Enums;

/** One inspection checklist item's outcome. Unchecked items have none. */
enum CheckResult: string
{
    case Ok = 'ok';
    case Fault = 'fault';
    case NotApplicable = 'na';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'OK',
            self::Fault => 'Fault',
            self::NotApplicable => 'N/A',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Fault => 'danger',
            self::NotApplicable => 'neutral',
        };
    }
}
