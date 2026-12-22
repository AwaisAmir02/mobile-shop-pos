<?php

namespace App\Models;

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Work on a machine, planned or a breakdown: the days it was down and the parts it used. */
class MaintenanceJob extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'number', 'work_centre_id', 'maintenance_plan_id', 'kind', 'status', 'problem', 'work_done', 'reported_on',
        'down_from', 'down_to', 'done_on', 'parts_cost', 'user_id', 'done_by', 'cancelled_at', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'kind' => MaintenanceKind::class, 'status' => MaintenanceJobStatus::class, 'reported_on' => 'date', 'down_from' => 'date',
            'down_to' => 'date', 'done_on' => 'date', 'parts_cost' => 'decimal:2', 'cancelled_at' => 'datetime',
        ];
    }

    public function workCentre(): BelongsTo
    {
        return $this->belongsTo(WorkCentre::class)->withoutGlobalScopes();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'maintenance_plan_id')->withoutGlobalScopes();
    }

    public function parts(): HasMany
    {
        return $this->hasMany(MaintenancePart::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->status === MaintenanceJobStatus::Open;
    }

    public function reference(): string
    {
        return 'MJ-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** The last day it was down: its end, or today while it is open with none. */
    public function downUntil(string $today): ?string
    {
        if ($this->down_from === null) {
            return null;
        }

        return $this->down_to?->toDateString() ?? ($this->isOpen() ? max($today, $this->down_from->toDateString()) : $this->done_on?->toDateString() ?? $this->down_from->toDateString());
    }
}
