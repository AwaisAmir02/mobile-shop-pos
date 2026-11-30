<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One part of a deal: "2 × Zinger burger" in "Deal 1". */
class DealItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'deal_id', 'menu_item_id', 'quantity'];

    protected $attributes = ['quantity' => 1];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
