<?php

namespace App\Models;

use App\Enums\CityDelivery;
use App\Enums\CourierKey;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A city, or an area of the courier's own city, it takes parcels for (App\Actions\CourierAreas). */
class CourierCity extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'courier_zone_id', 'branch_id', 'name', 'delivery', 'partner_courier', 'partner_city', 'partner_city_name', 'is_active'];

    protected function casts(): array
    {
        return ['delivery' => CityDelivery::class, 'partner_courier' => CourierKey::class, 'is_active' => 'boolean'];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(CourierZone::class, 'courier_zone_id');
    }

    /** The branch whose riders deliver here (Courier Network); none: the main branch. */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
