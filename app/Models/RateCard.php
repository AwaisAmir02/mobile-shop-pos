<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a courier charges per zone and weight (App\Actions\RateCards). One is the default; a shipper may have their own. */
class RateCard extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'is_default', 'is_active', 'fuel_percent', 'cod_fee_percent', 'cod_fee_minimum', 'return_percent'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean', 'fuel_percent' => 'decimal:2', 'cod_fee_percent' => 'decimal:2', 'cod_fee_minimum' => 'decimal:2', 'return_percent' => 'decimal:2'];
    }

    public function rates(): HasMany
    {
        return $this->hasMany(RateCardRate::class);
    }
}
