<?php

namespace App\Models;

use App\Enums\OrderConfirmationStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A buyer asked to confirm an online-store order or a social-channel sale
 * before it ships. Records the answer only: the order itself is left for the
 * shop to accept, reject or cancel.
 */
class OrderConfirmation extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'store_order_id', 'sale_id', 'phone', 'token', 'status',
        'sent_by_whatsapp', 'asked_at', 'answered_at', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderConfirmationStatus::class,
            'sent_by_whatsapp' => 'boolean',
            'asked_at' => 'datetime',
            'answered_at' => 'datetime',
        ];
    }

    public function storeOrder(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function isAnswered(): bool
    {
        return $this->status !== OrderConfirmationStatus::Asked;
    }

    public function url(): string
    {
        return route('order-confirmation.show', $this->token);
    }
}
