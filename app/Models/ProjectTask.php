<?php

namespace App\Models;

use App\Enums\TaskStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A piece of work on an agency's project (App\Actions\ProjectTasks): who does
 * it, by when, and where it stands. It carries no money; hours can be logged
 * against it (Timesheet::task).
 */
class ProjectTask extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'project_id', 'employee_id', 'title', 'details', 'due_on', 'status', 'done_at', 'user_id'];

    protected $attributes = ['status' => 'todo'];

    protected function casts(): array
    {
        return ['status' => TaskStatus::class, 'due_on' => 'date', 'done_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function timesheets(): HasMany
    {
        return $this->hasMany(Timesheet::class);
    }

    public function isDone(): bool
    {
        return $this->status === TaskStatus::Done;
    }

    public function isLate(): bool
    {
        return ! $this->isDone() && $this->due_on !== null && $this->due_on->toDateString() < BatchExpiry::today();
    }

    /** Soonest due first, tasks with no date after those that have one. */
    public function scopeByDue(Builder $query): void
    {
        $query->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id');
    }
}
