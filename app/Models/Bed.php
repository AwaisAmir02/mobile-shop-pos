<?php

namespace App\Models;

use App\Enums\BedStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A bed. Occupied while a stay on it is open (bed_stays.to_at null); otherwise free, being cleaned or out of service. */
class Bed extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'ward_room_id', 'label', 'status'];

    protected $attributes = ['status' => 'free'];

    protected function casts(): array
    {
        return ['status' => BedStatus::class];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(WardRoom::class, 'ward_room_id')->withoutGlobalScopes();
    }

    public function openStay(): HasOne
    {
        return $this->hasOne(BedStay::class)->whereNull('to_at')->withoutGlobalScopes();
    }

    /** "General · Room 2 · Bed B". */
    public function fullLabel(): string
    {
        return implode(' · ', array_filter([$this->room?->ward?->name, $this->room?->name, 'Bed '.$this->label]));
    }
}
