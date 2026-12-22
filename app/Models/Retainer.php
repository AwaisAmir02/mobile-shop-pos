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
 * retainers:bill run, from its start date until it ends. With included_hours
 * set, the hours logged on it count against that allowance each calendar
 * month, and hours over it are charged once staff approve.
 */
class Retainer extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'name', 'amount', 'bill_day', 'starts_on', 'ends_on', 'status', 'user_id', 'currency', 'exchange_rate', 'included_hours', 'rollover_hours', 'hourly_rate', 'hours_since'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'bill_day' => 'integer', 'starts_on' => 'date', 'ends_on' => 'date', 'status' => RetainerStatus::class,
            'currency' => \App\Enums\Currency::class, 'exchange_rate' => 'decimal:4',
            'included_hours' => 'decimal:2', 'rollover_hours' => 'decimal:2', 'hourly_rate' => 'decimal:2',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function bills(): HasMany
    {
        return $this->hasMany(RetainerBill::class)->orderByDesc('period');
    }

    /** What was decided about its months' hours over the allowance. */
    public function extras(): HasMany
    {
        return $this->hasMany(RetainerExtra::class)->orderByDesc('period');
    }

    /** An amount in the retainer's currency. */
    public function money(float|string|null $amount): string
    {
        return $this->currency !== null ? $this->currency->format($amount) : 'Rs '.number_format((float) $amount, 2);
    }

    public function isActive(): bool
    {
        return $this->status === RetainerStatus::Active;
    }
}
