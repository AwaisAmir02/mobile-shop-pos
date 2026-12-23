<?php

namespace App\Enums;

/** A result against its reference range. */
enum LabFlag: string
{
    case Normal = 'normal';
    case Low = 'low';
    case High = 'high';
    case Abnormal = 'abnormal';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Low => 'Low',
            self::High => 'High',
            self::Abnormal => 'Abnormal',
        };
    }

    public function isOut(): bool
    {
        return $this !== self::Normal;
    }
}
