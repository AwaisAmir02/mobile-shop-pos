<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One zone's prices on a rate card. */
class RateCardRate extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'rate_card_id', 'courier_zone_id', 'half_kg', 'one_kg', 'extra_kg'];

    protected function casts(): array
    {
        return ['half_kg' => 'decimal:2', 'one_kg' => 'decimal:2', 'extra_kg' => 'decimal:2'];
    }
}
