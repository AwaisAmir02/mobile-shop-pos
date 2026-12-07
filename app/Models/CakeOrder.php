<?php

namespace App\Models;

use App\Enums\CakeOrderStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cake pre-order (App\Actions\CakeOrders): what the customer asked for, when
 * they collect it, the price agreed and the advance taken (a CustomerDeposit,
 * spent on the bill when the cake is collected).
 */
class CakeOrder extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'number', 'customer_id', 'size', 'flavour', 'message', 'design_note', 'pickup_at', 'price', 'customer_deposit_id', 'status', 'sale_id', 'user_id', 'cancelled_at', 'cancel_reason'];
    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['status' => 'booked'];

    protected function casts(): array
    {
        return ['pickup_at' => 'datetime', 'price' => 'decimal:2', 'status' => CakeOrderStatus::class, 'cancelled_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(CustomerDeposit::class, 'customer_deposit_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function reference(): string
    {
        return 'CK-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** What the deposit still holds for this order. */
    public function depositLeft(): float
    {
        return $this->deposit !== null && $this->deposit->status === \App\Enums\RecordStatus::Active ? round($this->deposit->remaining(), 2) : 0.0;
    }
}
