<?php

namespace App\Models;

use App\Enums\RetainerStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A monthly retainer (Company group P1, App\Actions\Retainers): a fixed
 * amount billed to a client on the same day each month, by the daily
 * retainers:bill run, from its start date until it ends.
 */
class Retainer extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'name', 'amount', 'bill_day', 'starts_on', 'ends_on', 'status', 'user_id', 'currency', 'exchange_rate'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'bill_day' => 'integer', 'starts_on' => 'date', 'ends_on' => 'date', 'status' => RetainerStatus::class, 'currency' => \App\Enums\Currency::class, 'exchange_rate' => 'decimal:4'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(RetainerBill::class)->orderByDesc('period');
    }

    public function isActive(): bool
    {
        return $this->status === RetainerStatus::Active;
    }
}
