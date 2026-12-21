<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bag, or a parcel travelling loose, on one trip. Not received once the trip is closed: missing. */
class CourierManifestItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'courier_manifest_id', 'courier_bag_id', 'consignment_id', 'received_at', 'received_branch_id', 'received_by'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(CourierManifest::class, 'courier_manifest_id')->withoutGlobalScopes();
    }

    public function bag(): BelongsTo
    {
        return $this->belongsTo(CourierBag::class, 'courier_bag_id')->withoutGlobalScopes();
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class)->withoutGlobalScopes();
    }

    public function receivedBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'received_branch_id')->withoutGlobalScopes();
    }
}
