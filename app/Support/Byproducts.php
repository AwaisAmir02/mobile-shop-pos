<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

/**
 * By-products of a production run (App\Actions\ProductionRuns): bran from
 * milling flour, offcuts from cutting cloth. Costed by their net realisable
 * value: each comes into stock at what the factory can sell it for, and that
 * value comes off the cost of what the run set out to make. Joint products
 * shared out by weight or sales value are not costed this way.
 */
class Byproducts
{
    public const MAX = 10;

    /**
     * @param  list<array{product_id?: mixed, quantity?: mixed, value?: mixed}>  $rows  value is per unit, in rupees
     * @return list<array{product: Product, quantity: int|float, value: float}>
     */
    public static function check(int $shopId, int $mainProductId, array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => filled($row['product_id'] ?? null) || filled($row['quantity'] ?? null)));

        if (count($rows) > self::MAX) {
            throw ValidationException::withMessages(['byproducts' => 'At most '.self::MAX.' by-products.']);
        }

        $checked = [];

        foreach ($rows as $i => $row) {
            $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) ($row['product_id'] ?? 0))
                ?? throw ValidationException::withMessages(["byproducts.$i.product_id" => 'Choose the by-product.']);

            if ($product->id === $mainProductId || isset($checked[$product->id])) {
                throw ValidationException::withMessages(["byproducts.$i.product_id" => $product->id === $mainProductId
                    ? 'That is what the run makes. Choose what else came out of it.' : $product->name.' is listed twice.']);
            }

            $product->unit->assertQuantity($row['quantity'] ?? '', "byproducts.$i.quantity", $product->name);
            $value = $row['value'] ?? '';

            if (! is_numeric($value) || (float) $value < 0 || (float) $value > 99999999) {
                throw ValidationException::withMessages(["byproducts.$i.value" => 'What one sells for, in rupees (0 if nothing).']);
            }

            $checked[$product->id] = ['product' => $product, 'quantity' => Quantity::normalize($row['quantity']), 'value' => round((float) $value, 2)];
        }

        return array_values($checked);
    }

    /** What they are worth together. @param  list<array{product: Product, quantity: int|float, value: float}>  $byproducts */
    public static function total(array $byproducts): float
    {
        return round(array_sum(array_map(fn (array $row) => Quantity::money($row['value'], $row['quantity']), $byproducts)), 2);
    }
}
