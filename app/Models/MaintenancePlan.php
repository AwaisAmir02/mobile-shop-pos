<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A preventive schedule: a task on a machine, every so many days or units made. */
class MaintenancePlan extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'work_centre_id', 'name', 'every_days', 'every_units', 'last_done_on', 'reminded_at', 'note', 'archived_at'];

    protected function casts(): array
    {
        return ['every_days' => 'integer', 'every_units' => 'float', 'last_done_on' => 'date', 'reminded_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function workCentre(): BelongsTo
    {
        return $this->belongsTo(WorkCentre::class)->withoutGlobalScopes();
    }

    /** "Every 30 days or 5,000 units". */
    public function interval(): string
    {
        $parts = array_filter([
            $this->every_days ? $this->every_days.' days' : null,
            $this->every_units ? rtrim(rtrim(number_format($this->every_units, 3), '0'), '.').' units' : null,
        ]);

        return 'Every '.implode(' or ', $parts);
    }
}
