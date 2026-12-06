<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hours a staff member worked on a project, and if they like one of its
 * milestones (Company group P2, App\Actions\Timesheets), at what an hour of
 * theirs cost on the day it was logged.
 */
class Timesheet extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'employee_id', 'project_id', 'project_milestone_id', 'worked_on', 'hours', 'hourly_cost', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'worked_on' => 'date',
            'hours' => 'decimal:2',
            'hourly_cost' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withoutGlobalScopes();
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class, 'project_milestone_id')->withoutGlobalScopes();
    }

    public function cost(): float
    {
        return round((float) $this->hours * (float) $this->hourly_cost, 2);
    }
}
