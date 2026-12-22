<?php

namespace App\Enums;

/** When a product is inspected: as it arrives from a supplier, or as it is made. */
enum InspectionStage: string
{
    case Incoming = 'incoming';
    case Final = 'final';

    public function label(): string
    {
        return match ($this) {
            self::Incoming => 'On arrival',
            self::Final => 'When made',
        };
    }
}
