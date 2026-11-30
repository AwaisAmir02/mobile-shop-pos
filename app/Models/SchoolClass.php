<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A class or grade (Class 5, FSc Pre-Medical, MDCAT batch). Fees are set per
 * class (ClassFee); students sit in one of its sections. Not called Class,
 * which PHP reserves.
 */
class SchoolClass extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'sort_order', 'grading_scale_id'];

    protected $attributes = ['sort_order' => 0];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ClassSection::class)->orderBy('name');
    }

    public function fees(): HasMany
    {
        return $this->hasMany(ClassFee::class);
    }
}
