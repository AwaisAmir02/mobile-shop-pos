<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a meal plan: a product (stock), a menu item (its recipe), or
 * a line of the shop's own words ("Lunch tiffin, chef's choice"). A weekday
 * sets it to that day only.
 */
class MealPlanItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'meal_plan_id', 'weekday', 'product_id', 'menu_item_id', 'name', 'quantity', 'unit_price'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'quantity' => 'decimal:3', 'unit_price' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function appliesOn(int $isoDay): bool
    {
        return $this->weekday === null || $this->weekday === $isoDay;
    }

    public function quantityLabel(): string
    {
        return rtrim(rtrim(number_format((float) $this->quantity, 3, '.', ''), '0'), '.');
    }
}
