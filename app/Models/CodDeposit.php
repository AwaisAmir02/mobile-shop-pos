<?php

namespace App\Models;

use App\Enums\CourierKey;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cash collected on delivery reaching the office (App\Actions\CodDeposits): from a rider, a partner courier, or straight from a receiver at the counter. */
class CodDeposit extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'courier_rider_id', 'courier', 'deposit_date', 'expected', 'counted', 'shortage', 'partner_charges', 'at_head_office', 'cod_remittance_id', 'payment_method', 'shop_account_id', 'note', 'status', 'user_id', 'cancelled_at', 'cancelled_by'];

    protected $attributes = ['status' => 'active'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['courier' => CourierKey::class, 'at_head_office' => 'boolean', 'partner_charges' => 'decimal:2', 'deposit_date' => 'date', 'expected' => 'decimal:2', 'counted' => 'decimal:2', 'shortage' => 'decimal:2', 'status' => RecordStatus::class, 'cancelled_at' => 'datetime'];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(CourierRider::class, 'courier_rider_id')->withoutGlobalScopes();
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    /** The branch's cash it went to head office with (Courier Network). */
    public function remittance(): BelongsTo
    {
        return $this->belongsTo(CodRemittance::class, 'cod_remittance_id')->withoutGlobalScopes();
    }

    public function consignments(): HasMany
    {
        return $this->hasMany(Consignment::class);
    }

    /** Paid at the counter with the parcel, by whoever collected it: undone with the parcel, not on its own. */
    public function isAtOffice(): bool
    {
        return $this->courier_rider_id === null && $this->courier === null;
    }

    public function from(): string
    {
        return $this->courier?->label() ?? $this->rider?->name() ?? 'At the office';
    }

    public function number(): string
    {
        return 'CD-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function isCancelled(): bool
    {
        return $this->status === RecordStatus::Cancelled;
    }
}
