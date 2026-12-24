<?php

namespace App\Enums;

enum ReactionSeverity: string
{
    case Mild = 'mild';
    case Moderate = 'moderate';
    case Severe = 'severe';
    case Fatal = 'fatal';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    public function badge(): string
    {
        return match ($this) {
            self::Mild => 'warning',
            self::Moderate, self::Severe, self::Fatal => 'danger',
        };
    }
}
