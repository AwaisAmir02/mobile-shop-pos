<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A table booked for a party at a time (Food group P2, App\Actions\TableReservations). */
class TableReservation extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'branch_id', 'dining_table_id', 'customer_id', 'name', 'party_size', 'starts_at', 'duration_minutes', 'status', 'note', 'food_order_id', 'reminded_at', 'user_id'];

    protected $attributes = ['status' => 'booked'];

    protected function casts(): array
    {
        return ['party_size' => 'integer', 'starts_at' => 'datetime', 'duration_minutes' => 'integer', 'status' => ReservationStatus::class, 'reminded_at' => 'datetime'];
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function endsAt(): CarbonInterface
    {
        return $this->starts_at->copy()->addMinutes($this->duration_minutes);
    }

    /** Past its hold time and nobody has come: for staff to mark a no-show. */
    public function isLate(int $holdMinutes): bool
    {
        return $this->status === ReservationStatus::Booked && now()->greaterThan($this->starts_at->copy()->addMinutes($holdMinutes));
    }

    /** "a table for 4", the reminder's last part. */
    public function partyLabel(): string
    {
        return 'a table for '.$this->party_size;
    }
}
