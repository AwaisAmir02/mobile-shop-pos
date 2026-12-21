<?php

namespace App\Models;

use App\Enums\CourierKey;
use App\Enums\ShipmentStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A parcel booked with a partner courier, under their own tracking number (App\Actions\ParcelForwards). A parcel can be sent more than once. */
class ConsignmentForward extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'consignment_id', 'courier_connection_id', 'courier', 'tracking_number', 'label_url', 'city_name', 'status', 'courier_status', 'last_checked_at', 'last_error', 'user_id', 'cancelled_at'];

    protected $attributes = ['status' => 'booked'];

    protected function casts(): array
    {
        return ['courier' => CourierKey::class, 'status' => ShipmentStatus::class, 'last_checked_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class)->withoutGlobalScopes();
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(CourierConnection::class, 'courier_connection_id')->withoutGlobalScopes();
    }

    /** What CourierProvider asks about: it reads only the tracking number and label of a Shipment. Never saved. */
    public function asShipment(): Shipment
    {
        return new Shipment(['tracking_number' => $this->tracking_number, 'label_url' => $this->label_url]);
    }
}
