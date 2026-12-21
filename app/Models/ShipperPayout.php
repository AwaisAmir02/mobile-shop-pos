<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shipper's COD paid out to them (App\Actions\ShipperPayouts): what was
 * collected, less the tax withheld on it and the courier's charges.
 */
class ShipperPayout extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'customer_id', 'payout_date', 'cod_total', 'tax_rate', 'tax_withheld', 'charges', 'sales_tax', 'net_amount', 'payment_method', 'shop_account_id', 'reference', 'sale_id', 'note', 'status', 'user_id', 'cancelled_at', 'cancelled_by'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'payout_date' => 'date', 'cod_total' => 'decimal:2', 'tax_rate' => 'decimal:2', 'tax_withheld' => 'decimal:2', 'charges' => 'decimal:2', 'sales_tax' => 'decimal:2',
            'net_amount' => 'decimal:2', 'status' => RecordStatus::class, 'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShipperPayoutItem::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function number(): string
    {
        return 'SP-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function isCancelled(): bool
    {
        return $this->status === RecordStatus::Cancelled;
    }

    /** "2%", as it was on the day. */
    public function taxRateLabel(): string
    {
        return rtrim(rtrim(number_format((float) $this->tax_rate, 2), '0'), '.').'%';
    }
}
