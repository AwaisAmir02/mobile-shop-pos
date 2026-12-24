<?php

namespace App\Enums;

/** Which of an authority's two systems a shop's connection posts to. */
enum FiscalEnvironment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    public function label(): string
    {
        return match ($this) {
            self::Sandbox => 'Sandbox (test)',
            self::Production => 'Production (live)',
        };
    }
}
