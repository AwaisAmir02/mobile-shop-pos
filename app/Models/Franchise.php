<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The terms of a branch run by its own owner (App\Actions\Franchises). A branch sees only its own. */
class Franchise extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'owner_name', 'owner_phone', 'owner_cnic', 'booking_percent', 'delivery_percent', 'delivery_fee', 'payout_details', 'started_on', 'ended_on'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['booking_percent' => 'decimal:2', 'delivery_percent' => 'decimal:2', 'delivery_fee' => 'decimal:2', 'started_on' => 'date', 'ended_on' => 'date'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function entries(): HasMany
    {
        return $this->hasMany(FranchiseEntry::class)->withoutGlobalScopes();
    }

    /** Running on this date: today's when none is given. */
    public function scopeRunning(Builder $query, ?string $date = null): Builder
    {
        $date ??= BatchExpiry::today();

        return $query->whereDate('started_on', '<=', $date)->where(fn (Builder $q) => $q->whereNull('ended_on')->orWhereDate('ended_on', '>=', $date));
    }

    public function isRunningOn(string $date): bool
    {
        return $this->started_on->toDateString() <= $date && ($this->ended_on === null || $this->ended_on->toDateString() >= $date);
    }

    public function hasEnded(): bool
    {
        return $this->ended_on !== null && $this->ended_on->toDateString() < BatchExpiry::today();
    }

    /** What head office owes it; minus when it was paid for a parcel that was reopened since. */
    public function balance(): float
    {
        return round((float) $this->entries()->whereNull('cancelled_at')->sum('amount'), 2);
    }

    public function termsLabel(): string
    {
        $percent = fn ($value) => rtrim(rtrim(number_format((float) $value, 2), '0'), '.').'%';
        $delivery = array_filter([(float) $this->delivery_percent > 0 ? $percent($this->delivery_percent) : null, (float) $this->delivery_fee > 0 ? 'Rs '.number_format((float) $this->delivery_fee, 2) : null]);

        return $percent($this->booking_percent).' for booking, '.($delivery === [] ? 'nothing' : implode(' plus ', $delivery)).' for delivering';
    }
}
