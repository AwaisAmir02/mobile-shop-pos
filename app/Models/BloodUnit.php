<?php

namespace App\Models;

use App\Enums\BloodComponent;
use App\Enums\BloodDiscardReason;
use App\Enums\BloodGroup;
use App\Enums\BloodUnitStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bag in the blood bank: a component from a donation here, or received
 * already screened from a regional blood centre. Its status moves forward
 * only (tests, shelf, cross-matched, issued or discarded), through
 * App\Actions\BloodBank.
 */
class BloodUnit extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'unit_no', 'blood_donation_id', 'component', 'blood_group', 'volume_ml', 'collected_at', 'expires_at', 'status',
        'received_from', 'reserved_request_id', 'discard_reason', 'discard_note', 'discarded_at', 'discarded_by', 'user_id'];

    protected function casts(): array
    {
        return [
            'component' => BloodComponent::class,
            'blood_group' => BloodGroup::class,
            'collected_at' => 'datetime',
            'expires_at' => 'datetime',
            'status' => BloodUnitStatus::class,
            'discard_reason' => BloodDiscardReason::class,
            'discarded_at' => 'datetime',
        ];
    }

    public function donation(): BelongsTo
    {
        return $this->belongsTo(BloodDonation::class, 'blood_donation_id')->withoutGlobalScopes();
    }

    /** On the shelf and still in date: available, or cross-matched and held. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->whereIn('status', [BloodUnitStatus::Available->value, BloodUnitStatus::Reserved->value])->where('expires_at', '>', now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
