<?php

namespace App\Models;

use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\FoodOrderType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order being served (Food group P1): dine-in at a table, takeaway or
 * delivery. Its lines go to the kitchen on tickets; when it is paid each
 * share of it becomes its own Sale (App\Actions\FoodOrders::bill), and only
 * then does any stock move. Until then it is not a sale anywhere.
 */
class FoodOrder extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = [
        'shop_id', 'branch_id', 'number', 'order_date', 'order_type', 'dining_table_id', 'waiter_id', 'customer_id', 'guests', 'status', 'note',
        'delivery_name', 'delivery_phone', 'delivery_address', 'delivery_charge', 'opened_by', 'billed_at', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'store_order_id',
    ];

    protected $attributes = ['status' => 'open', 'delivery_charge' => 0];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'order_type' => FoodOrderType::class,
            'status' => FoodOrderStatus::class,
            'guests' => 'integer',
            'delivery_charge' => 'decimal:2',
            'billed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(FoodOrderItem::class)->orderBy('id');
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'waiter_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class)->orderBy('id');
    }

    /** The delivery platform's order it came from (Food group P2), if any. */
    public function storeOrder(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class);
    }

    /** Guest lines from the table's QR page still waiting for staff. */
    public function pendingCount(): int
    {
        return $this->items->filter(fn (FoodOrderItem $item) => $item->status === FoodItemStatus::Pending)->count();
    }

    public function isOpen(): bool
    {
        return $this->status === FoodOrderStatus::Open;
    }

    /** "Token 12" at the counter, "T4" at a table. */
    public function label(): string
    {
        return $this->order_type === FoodOrderType::DineIn && $this->diningTable !== null
            ? $this->diningTable->name.' · #'.$this->number
            : $this->order_type->label().' #'.$this->number;
    }

    /** What the lines still on it come to, before any charge. */
    public function itemsTotal(): float
    {
        return round($this->items->filter(fn (FoodOrderItem $item) => $item->status->isBillable())->sum(fn (FoodOrderItem $item) => (float) $item->unit_price * $item->quantity), 2);
    }

    /** Lines not yet sent to the kitchen. */
    public function unsentCount(): int
    {
        return $this->items->filter(fn (FoodOrderItem $item) => $item->status === FoodItemStatus::New)->count();
    }
}
