<?php

namespace App\Models;

use App\Enums\RecipeOwner;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One ingredient of a recipe: how much of a stock product one of its owner takes (0.15 kg chicken). */
class RecipeLine extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'recipeable_type', 'recipeable_id', 'product_id', 'quantity'];

    protected function casts(): array
    {
        return ['recipeable_type' => RecipeOwner::class, 'quantity' => 'decimal:3'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
