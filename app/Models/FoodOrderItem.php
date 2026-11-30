<?php

namespace App\Models;

use App\Enums\FoodItemStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line on a food order: a menu item with its chosen add-ons (kept as
 * chosen, with their prices), or a product sold as it is. kot_number is the
 * kitchen ticket it went on; sale_id the share it was billed on.
 */
class FoodOrderItem extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'food_order_id', 'menu_item_id', 'product_id', 'name', 'quantity', 'unit_price', 'modifiers', 'note', 'kitchen_station_id',
        'kot_number', 'status', 'sent_at', 'ready_at', 'voided_at', 'voided_by', 'void_reason', 'sale_id', 'by_guest',
    ];

    protected $attributes = ['status' => 'new', 'by_guest' => false];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'modifiers' => 'array',
            'status' => FoodItemStatus::class,
            'sent_at' => 'datetime',
            'ready_at' => 'datetime',
            'voided_at' => 'datetime',
            'by_guest' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(FoodOrder::class, 'food_order_id');
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    /** "Large, Extra cheese" */
    public function modifierText(): string
    {
        return collect($this->modifiers ?? [])->pluck('name')->implode(', ');
    }

    /** IDs of the add-ons chosen. @return list<int> */
    public function optionIds(): array
    {
        return array_values(array_map('intval', array_column($this->modifiers ?? [], 'option_id')));
    }
}
