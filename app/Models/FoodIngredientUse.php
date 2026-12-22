<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock a recipe took (App\Actions\Recipes): for a menu line on a bill, or
 * for a bakery production run. One row per batch drawn; a shortfall row is
 * what the recipe wanted but stock didn't hold, never taken, valued at the
 * ingredient's last cost for the food-cost report only.
 */
class FoodIngredientUse extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'sale_id', 'sale_item_id', 'production_run_id', 'work_order_id', 'maintenance_part_id', 'product_id', 'stock_in_id', 'quantity', 'cost_price', 'shortfall', 'used_on'];

    protected $attributes = ['shortfall' => false];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'cost_price' => 'decimal:2', 'shortfall' => 'boolean', 'used_on' => 'date'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function value(): float
    {
        return \App\Support\Quantity::money($this->cost_price ?? 0, $this->quantity);
    }
}
