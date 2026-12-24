<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Medicine the dispensary sent to the ward against a doctor's order: stock
 * out on the admission's running bill (sale_id). Cancelling that bill
 * brings the stock back and marks the supply cancelled.
 */
class MedicationSupply extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'medication_order_id', 'admission_id', 'product_id', 'quantity', 'sale_id', 'cancelled_at', 'user_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'cancelled_at' => 'datetime'];
    }

    public function scopeStanding(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MedicationOrder::class, 'medication_order_id')->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
