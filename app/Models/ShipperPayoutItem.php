<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One parcel on a payout: its cash, the tax withheld on that cash, and its charge. Kept when the payout is cancelled. */
class ShipperPayoutItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'shipper_payout_id', 'consignment_id', 'cod_amount', 'tax_withheld', 'charge'];

    protected function casts(): array
    {
        return ['cod_amount' => 'decimal:2', 'tax_withheld' => 'decimal:2', 'charge' => 'decimal:2'];
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class)->withoutGlobalScopes();
    }
}
