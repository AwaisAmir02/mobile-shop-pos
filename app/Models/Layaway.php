<?php

namespace App\Models;

use App\Enums\LayawayStatus;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Items held for a customer against deposits (clothing shops,
 * App\Actions\Layaways). The items stay in stock, held from the register
 * (StockAvailability); the deposits are the customer's until the pickup bill
 * uses them.
 */
class Layaway extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'branch_id', 'customer_id', 'status', 'hold_until', 'note', 'collected_at', 'cancelled_at', 'sale_id', 'user_id'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return [
            'status' => LayawayStatus::class,
            'hold_until' => 'date',
            'collected_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(LayawayLine::class)->orderBy('id');
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(CustomerDeposit::class)->where('status', RecordStatus::Active->value)->orderBy('id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function reference(): string
    {
        return 'LAY-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function isOpen(): bool
    {
        return $this->status === LayawayStatus::Open;
    }

    public function total(): float
    {
        return round((float) $this->lines->sum(fn (LayawayLine $line) => $line->lineTotal()), 2);
    }

    /** What the deposits still hold for it. */
    public function deposited(): float
    {
        return round((float) $this->deposits->sum(fn (CustomerDeposit $deposit) => $deposit->remaining()), 2);
    }

    /** Past the date the shop agreed to hold it to. */
    public function isOverdue(): bool
    {
        return $this->isOpen() && $this->hold_until !== null && $this->hold_until->isBefore(today());
    }
}
