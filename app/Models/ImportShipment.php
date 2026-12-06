<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An importer's shipment against a purchase order (Company group P2,
 * App\Actions\ImportShipments): its letter of credit, bill of lading, vessel
 * and dates, the goods receipts made against it and the landed charges spread
 * over what they brought in. Not a courier parcel: that is App\Models\Shipment.
 */
class ImportShipment extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'purchase_order_id', 'number', 'reference', 'lc_number', 'lc_bank', 'lc_date', 'bl_number', 'vessel', 'containers', 'port', 'shipped_on', 'expected_on', 'arrived_on', 'cleared_on', 'allocation_basis', 'note', 'user_id', 'cancelled_at'];

    protected $attributes = ['allocation_basis' => 'value'];

    protected function casts(): array
    {
        return [
            'lc_date' => 'date',
            'shipped_on' => 'date',
            'expected_on' => 'date',
            'arrived_on' => 'date',
            'cleared_on' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class)->withoutGlobalScopes();
    }

    public function grns(): HasMany
    {
        return $this->hasMany(Grn::class)->withoutGlobalScopes()->where('status', '!=', 'cancelled')->orderBy('id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(LandedCharge::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function reference(): string
    {
        return 'SHP-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    /** Where it is, from its dates: the last step reached. */
    public function stage(): string
    {
        return match (true) {
            $this->isCancelled() => 'Cancelled',
            $this->cleared_on !== null => 'Cleared',
            $this->arrived_on !== null => 'Arrived',
            $this->shipped_on !== null => 'In transit',
            $this->lc_date !== null || $this->lc_number !== null => 'LC opened',
            default => 'Planned',
        };
    }
}
