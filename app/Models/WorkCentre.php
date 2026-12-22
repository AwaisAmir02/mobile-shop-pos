<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A machine or line (App\Actions\WorkCentres): the one register capacity scheduling and maintenance share. */
class WorkCentre extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'code', 'name', 'hours_per_day', 'working_days', 'crew', 'headcount', 'note', 'archived_at'];

    protected function casts(): array
    {
        return ['hours_per_day' => 'float', 'working_days' => 'array', 'crew' => 'integer', 'headcount' => 'integer', 'archived_at' => 'datetime'];
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    public function staff(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'work_centre_staff')->withTimestamps();
    }

    public function closures(): HasMany
    {
        return $this->hasMany(WorkCentreClosure::class)->orderBy('closed_on');
    }

    public function label(): string
    {
        return $this->code.' · '.$this->name;
    }

    public function worksOn(int $isoWeekday): bool
    {
        return in_array($isoWeekday, array_map('intval', $this->working_days ?? []), true);
    }

    /** People on it when attendance doesn't say. */
    public function usualPeople(): int
    {
        return $this->headcount ?? $this->crew;
    }
}
