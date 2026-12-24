<?php

namespace App\Enums;

/** The business activity a registered person has in its FBR sales tax profile; it decides the sandbox scenarios. */
enum FbrActivity: string
{
    case Manufacturer = 'manufacturer';
    case Importer = 'importer';
    case Distributor = 'distributor';
    case Wholesaler = 'wholesaler';
    case Exporter = 'exporter';
    case Retailer = 'retailer';
    case ServiceProvider = 'service_provider';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ServiceProvider => 'Service provider',
            default => ucfirst($this->value),
        };
    }

    /** Sells on to shops, so its scenarios include the retail ones. */
    public function sellsToRetail(): bool
    {
        return in_array($this, [self::Distributor, self::Wholesaler, self::Retailer], true);
    }
}
