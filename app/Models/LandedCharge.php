<?php

namespace App\Models;

use App\Enums\LandedChargeKind;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A charge paid to land a shipment (duty, clearing, freight…), spread over its batches (App\Actions\LandedCosts). */
class LandedCharge extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'import_shipment_id', 'kind', 'label', 'amount', 'paid_on', 'payment_method', 'shop_account_id', 'user_id', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'kind' => LandedChargeKind::class,
            'amount' => 'decimal:2',
            'paid_on' => 'date',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id')->withoutGlobalScopes();
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(LandedChargeAllocation::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class)->withoutGlobalScopes();
    }

    public function isCancelled(): bool
    {
        return $this->status === RecordStatus::Cancelled;
    }

    public function description(): string
    {
        return $this->kind->label().($this->label ? ': '.$this->label : '');
    }
}
