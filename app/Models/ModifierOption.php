<?php

namespace App\Models;

use App\Enums\RecipeOwner;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One choice in a group ("Large +Rs 300", "Extra cheese +Rs 100"), with any stock it takes of its own. */
class ModifierOption extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'modifier_group_id', 'name', 'price', 'sort_order'];

    protected $attributes = ['price' => 0];

    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ModifierGroup::class, 'modifier_group_id');
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class, 'recipeable_id')->where('recipeable_type', RecipeOwner::ModifierOption->value)->orderBy('id');
    }
}
