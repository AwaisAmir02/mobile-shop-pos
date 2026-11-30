<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A section of the menu (Burgers, BBQ, Drinks), with the station its items are cooked at by default. */
class MenuCategory extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'kitchen_station_id', 'sort_order'];

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class)->orderBy('sort_order')->orderBy('name');
    }
}
