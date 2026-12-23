<?php

namespace App\Models;

use App\Enums\WaitlistStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer waiting for one full time of one service (App\Actions\Waitlist),
 * joined from the booking page. When a place frees up the first in line is
 * offered it, held for them until offer_expires_at, then the next.
 */
class WaitlistEntry extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'service_item_id', 'employee_id', 'customer_id', 'starts_at', 'name', 'phone', 'status', 'offered_at', 'offer_expires_at', 'notify_error', 'appointment_id'];

    protected $attributes = ['status' => 'waiting'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'status' => WaitlistStatus::class,
            'starts_at' => 'datetime',
            'offered_at' => 'datetime',
            'offer_expires_at' => 'datetime',
        ];
    }

    public function serviceItem(): BelongsTo
    {
        return $this->belongsTo(ServiceItem::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class)->withoutGlobalScopes();
    }

    /** Offered and still held for them. */
    public function holdsPlace(): bool
    {
        return $this->status === WaitlistStatus::Offered && $this->offer_expires_at?->isFuture();
    }
}
