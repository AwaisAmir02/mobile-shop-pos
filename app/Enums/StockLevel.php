<?php

namespace App\Enums;

use App\Models\Product;

/** Where a product's stock stands, for the Stock in Hand report's badge and filter. */
enum StockLevel: string
{
    case InStock = 'in_stock';
    case Low = 'low';
    case Out = 'out';

    public function label(): string
    {
        return match ($this) {
            self::InStock => 'In stock',
            self::Low => 'Low stock',
            self::Out => 'Out of stock',
        };
    }

    /** The same rule as the Products stock badge (Product::isOutOfStock, isLowStock). */
    public static function of(Product $product): self
    {
        return match (true) {
            $product->isOutOfStock() => self::Out,
            $product->isLowStock() => self::Low,
            default => self::InStock,
        };
    }

    /** @return list<self> what the report can be narrowed to */
    public static function filters(): array
    {
        return [self::Low, self::Out];
    }
}
