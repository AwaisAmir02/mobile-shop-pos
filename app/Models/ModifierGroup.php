<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A choice on a menu item: "Size" (pick exactly 1) or "Extras" (pick up to 3).
 * min_choices 1 makes it required.
 */
class ModifierGroup extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'min_choices', 'max_choices'];

    protected $attributes = ['min_choices' => 0, 'max_choices' => 1];

    protected function casts(): array
    {
        return ['min_choices' => 'integer', 'max_choices' => 'integer'];
    }

    public function options(): HasMany
    {
        return $this->hasMany(ModifierOption::class)->orderBy('sort_order')->orderBy('id');
    }
}
