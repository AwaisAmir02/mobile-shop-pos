<?php

namespace App\Models;

use App\Enums\AlterationStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A garment taken in for altering (clothing shops, App\Actions\Alterations):
 * what to do, the charge, when it's promised, and where it stands. Billed
 * once, when collected, as one line on an ordinary sale.
 */
class Alteration extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'branch_id', 'customer_id', 'description', 'charge', 'received_on', 'pickup_on', 'status', 'ready_at', 'collected_at', 'cancelled_at', 'sale_id', 'user_id'];

    protected $attributes = ['status' => 'received', 'charge' => 0];

    protected function casts(): array
    {
        return [
            'status' => AlterationStatus::class,
            'charge' => 'decimal:2',
            'received_on' => 'date',
            'pickup_on' => 'date',
            'ready_at' => 'datetime',
            'collected_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function reference(): string
    {
        return 'ALT-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /** Past its pickup date and still not ready. */
    public function isLate(): bool
    {
        return $this->status === AlterationStatus::Received && $this->pickup_on !== null && $this->pickup_on->isBefore(today());
    }
}
