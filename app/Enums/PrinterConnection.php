<?php

namespace App\Enums;

/** How the print agent reaches a printer: a network printer by IP and port (raw, usually 9100), or one installed in Windows (USB) by its name. */
enum PrinterConnection: string
{
    case Network = 'network';
    case Windows = 'windows';

    public function label(): string
    {
        return match ($this) {
            self::Network => 'Network (IP address)',
            self::Windows => 'Installed in Windows (USB)',
        };
    }
}
