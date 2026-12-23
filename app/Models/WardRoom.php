<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A room in a ward, at one rate a day for each of its beds (a general room, a private room). */
class WardRoom extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'ward_id', 'name', 'daily_rate'];

    protected function casts(): array
    {
        return ['daily_rate' => 'decimal:2'];
    }

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class)->withoutGlobalScopes();
    }

    public function beds(): HasMany
    {
        return $this->hasMany(Bed::class)->orderBy('label');
    }
}
