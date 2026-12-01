<?php

namespace App\Enums;

/** What the Purchase Report adds its stock-in lines up by. */
enum PurchaseGrouping: string
{
    case Vendor = 'vendor';
    case Product = 'product';
    case Receipt = 'receipt';

    public function label(): string
    {
        return match ($this) {
            self::Vendor => 'Vendor',
            self::Product => 'Product',
            self::Receipt => 'Receipt',
        };
    }
}
