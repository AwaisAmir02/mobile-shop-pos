<?php

namespace App\Models;

use App\Enums\LoyaltyEntryType;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasCancellation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One event on a customer's loyalty points. See App\Actions\LoyaltyPoints.
 * Points are good at every branch, so rows are never hidden by branch;
 * branch_id only records where it happened.
 */
class LoyaltyEntry extends Model
{
    use BelongsToShop, BelongsToBranch, HasCancellation;

    protected $fillable = [
        'shop_id',
        'branch_id',
        'customer_id',
        'user_id',
        'type',
        'points',
        'remaining',
        'expires_on',
        'entry_date',
        'sale_id',
        'sale_payment_id',
        'sale_points',
        'rate',
        'note',
        'status',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected $attributes = ['status' => 'active', 'remaining' => 0, 'sale_points' => 0];

    public static function appliesBranchScope(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'type' => LoyaltyEntryType::class,
            'points' => 'integer',
            'remaining' => 'integer',
            'sale_points' => 'integer',
            'rate' => 'decimal:2',
            'expires_on' => 'date',
            'entry_date' => 'date',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function draws(): HasMany
    {
        return $this->hasMany(LoyaltyDraw::class, 'entry_id');
    }

    /** "Earned on INV-000012", "Used on INV-000013", "Expired", "Taken back from INV-000012". */
    public function describe(): string
    {
        $invoice = $this->sale_id ? 'INV-'.str_pad((string) $this->sale_id, 6, '0', STR_PAD_LEFT) : null;

        return match ($this->type) {
            LoyaltyEntryType::Earn => $invoice ? 'Earned on '.$invoice : 'Earned',
            LoyaltyEntryType::Redeem => $invoice ? 'Used on '.$invoice : 'Used',
            LoyaltyEntryType::Expire => 'Expired',
            LoyaltyEntryType::TakeBack => $invoice ? 'Taken back from '.$invoice : 'Taken back',
        };
    }
}
