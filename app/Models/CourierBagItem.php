<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One parcel put into a bag, and when it was scanned out at the other end. */
class CourierBagItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'courier_bag_id', 'consignment_id', 'received_at'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class)->withoutGlobalScopes();
    }
}
