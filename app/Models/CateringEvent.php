<?php

namespace App\Models;

use App\Enums\CateringStatus;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A catering event (Food group P2, App\Actions\CateringEvents): who, when,
 * where and how many, its quote options, the option chosen with a deposit,
 * and the one bill made after the event on the final headcount.
 */
class CateringEvent extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = [
        'shop_id', 'number', 'customer_id', 'title', 'event_date', 'event_time', 'venue', 'guests_expected', 'guests_guaranteed', 'guests_final',
        'status', 'chosen_option_id', 'note', 'schedule', 'sale_id', 'user_id', 'confirmed_at', 'cancelled_at', 'cancel_reason',
    ];
    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['status' => 'enquiry'];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'guests_expected' => 'integer',
            'guests_guaranteed' => 'integer',
            'guests_final' => 'integer',
            'status' => CateringStatus::class,
            'schedule' => 'array',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(CateringOption::class)->orderBy('sort_order')->orderBy('id');
    }

    public function chosenOption(): BelongsTo
    {
        return $this->belongsTo(CateringOption::class, 'chosen_option_id');
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(CustomerDeposit::class)->orderBy('id');
    }

    /** Who works it (App\Actions\CateringCrew). */
    public function staff(): HasMany
    {
        return $this->hasMany(CateringEventStaff::class)->orderByRaw('arrive_at IS NULL')->orderBy('arrive_at')->orderBy('id');
    }

    /** What it takes along. */
    public function equipment(): HasMany
    {
        return $this->hasMany(CateringEventEquipment::class)->orderBy('id');
    }

    public function reference(): string
    {
        return 'EV-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** The headcount the bill is for: the final count, never below the guaranteed one. */
    public function billedGuests(?int $final = null): int
    {
        return max((int) ($final ?? $this->guests_final ?? $this->guests_guaranteed ?? $this->guests_expected), (int) ($this->guests_guaranteed ?? 0));
    }

    /** What the deposits taken for it still hold. */
    public function depositsLeft(): float
    {
        return round(CustomerDeposit::withoutGlobalScopes()->where('catering_event_id', $this->id)->where('status', RecordStatus::Active->value)->get()->sum(fn (CustomerDeposit $d) => $d->remaining()), 2);
    }
}
