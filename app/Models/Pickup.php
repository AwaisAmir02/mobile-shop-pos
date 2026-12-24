<?php

namespace App\Models;

use App\Enums\PickupStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A courier's rider calling on a shipper to collect parcels (App\Actions\Pickups),
 * or, with a parcel of its own (consignment_id), on a shipper's buyer to
 * collect a reverse pickup.
 */
class Pickup extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'branch_id', 'customer_id', 'consignment_id', 'courier_rider_id', 'pickup_date', 'time_window', 'address', 'phone', 'expected_parcels', 'collected_parcels',
        'status', 'note', 'user_id', 'collected_at', 'cancelled_at',
    ];

    protected $attributes = ['status' => 'scheduled'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['status' => PickupStatus::class, 'pickup_date' => 'date', 'expected_parcels' => 'integer', 'collected_parcels' => 'integer', 'collected_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** A reverse pickup's one parcel, collected from the shipper's buyer rather than the shipper. */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Consignment::class, 'consignment_id')->withoutGlobalScopes();
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(CourierRider::class, 'courier_rider_id')->withoutGlobalScopes();
    }
}
