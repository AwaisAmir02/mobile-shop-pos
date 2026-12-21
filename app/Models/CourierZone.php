<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A price area of a courier company ("Within city", "Other cities"): its rate cards price per zone (App\Actions\CourierAreas). */
class CourierZone extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'sort_order'];

    public function cities(): HasMany
    {
        return $this->hasMany(CourierCity::class)->orderBy('name');
    }
}
