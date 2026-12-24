<?php

namespace App\Enums;

/** What the five-digit value in a weighing scale's label barcode is (App\Support\ScaleBarcode). */
enum ScaleBarcodeKind: string
{
    /** Grams (or millilitres): 01250 is 1.250 kg. */
    case Weight = 'weight';
    /** The price of the piece in whole rupees: 00480 is Rs 480. */
    case Price = 'price';

    public function label(): string
    {
        return match ($this) {
            self::Weight => 'Weight in grams',
            self::Price => 'Price in rupees',
        };
    }
}
