<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hours a staff member worked on a project, and if they like one of its
 * milestones or tasks (Company group P2, App\Actions\Timesheets), at what an hour of
 * theirs cost on the day it was logged; or on a retainer.
 * project_hour_bill_id is the invoice the hours were billed on, where a
 * project bills by the hour (App\Actions\ProjectHours).
 */
class Timesheet extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'employee_id', 'project_id', 'retainer_id', 'project_milestone_id', 'project_task_id', 'project_hour_bill_id', 'is_chargeable', 'worked_on', 'hours', 'hourly_cost', 'note', 'user_id'];

    protected function casts(): array
    {
        return [
            'worked_on' => 'date',
            'is_chargeable' => 'boolean',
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

    public function retainer(): BelongsTo
    {
        return $this->belongsTo(Retainer::class)->withoutGlobalScopes();
    }

    public function hourBill(): BelongsTo
    {
        return $this->belongsTo(ProjectHourBill::class, 'project_hour_bill_id')->withoutGlobalScopes();
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class, 'project_milestone_id')->withoutGlobalScopes();
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(ProjectTask::class, 'project_task_id')->withoutGlobalScopes();
    }

    public function cost(): float
    {
        return round((float) $this->hours * (float) $this->hourly_cost, 2);
    }
}
