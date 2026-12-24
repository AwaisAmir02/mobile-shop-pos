<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A set as it came out of one load: sterile until a date, then where it was sent and when it came back. */
class SterilePack extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'sterilization_cycle_id', 'sterile_set_id', 'sterile_until', 'ward_id', 'operation_theatre_id', 'issued_to', 'issued_at',
        'issued_by', 'returned_at'];

    protected function casts(): array
    {
        return ['sterile_until' => 'date', 'issued_at' => 'datetime', 'returned_at' => 'datetime'];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(SterilizationCycle::class, 'sterilization_cycle_id')->withoutGlobalScopes();
    }

    public function set(): BelongsTo
    {
        return $this->belongsTo(SterileSet::class, 'sterile_set_id')->withoutGlobalScopes();
    }

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class)->withoutGlobalScopes();
    }

    public function theatre(): BelongsTo
    {
        return $this->belongsTo(OperationTheatre::class, 'operation_theatre_id')->withoutGlobalScopes();
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /** Where it went, as words. */
    public function destination(): ?string
    {
        return $this->ward?->name ?? $this->theatre?->name ?? $this->issued_to;
    }
}
