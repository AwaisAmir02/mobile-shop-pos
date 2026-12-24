<?php

namespace App\Support;

use App\Enums\ScaleBarcodeKind;
use App\Models\Product;
use App\Models\Shop;

/**
 * Labels printed by a shop's weighing scale (a kiryana's loose daal, meat,
 * sweets): a 13-digit EAN code that starts with the scale's prefix (20 to 29,
 * the range kept for in-store codes), then the item's 5-digit code (its PLU,
 * saved as the product's barcode), then a 5-digit value, then the check digit:
 *
 *   PP IIIII VVVVV C      e.g. 21 00042 01250 9 = item 42, 1.250 kg
 *
 * The value is the weight in grams or the price in whole rupees, as the shop
 * sets its scale (ScaleBarcodeKind). Only for products sold by weight or
 * volume. Nothing about the scale itself is needed: any scale that prints
 * this layout works.
 */
class ScaleBarcode
{
    /** @return array{product: Product, quantity: int|float}|null null when it isn't this shop's scale label */
    public static function read(Shop $shop, string $code): ?array
    {
        $prefix = $shop->scale_barcode_prefix;

        if ($prefix === null || ! preg_match('/^\d{13}$/', $code) || ! str_starts_with($code, (string) $prefix) || ! self::checkDigitOk($code)) {
            return null;
        }

        $item = substr($code, 2, 5);
        $value = (int) substr($code, 7, 5);
        // The PLU as typed on the product, with or without its leading zeros.
        $product = Product::query()
            ->where('shop_id', $shop->id)
            ->whereIn('barcode', array_values(array_unique([$item, ltrim($item, '0')])))
            ->first();

        if ($product === null || ! $product->unit->allowsDecimals() || $value <= 0) {
            return null;
        }

        $quantity = match ($shop->scale_barcode_kind ?? ScaleBarcodeKind::Weight) {
            ScaleBarcodeKind::Weight => $value / 1000,
            // The scale priced it at the product's rate, so the weight is the price over the rate.
            ScaleBarcodeKind::Price => (float) $product->price > 0 ? $value / (float) $product->price : 0,
        };

        $quantity = Quantity::normalize(round($quantity, Quantity::DECIMALS));

        return Quantity::compare($quantity, 0) > 0 ? ['product' => $product, 'quantity' => $quantity] : null;
    }

    public static function checkDigitOk(string $code): bool
    {
        $sum = 0;

        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $code[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $code[12];
    }
}
