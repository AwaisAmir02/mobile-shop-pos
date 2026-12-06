<?php

namespace App\Actions;

use App\Enums\SalaryType;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Timesheets (Company group P2): hours a staff member (a payroll Employee)
 * worked on a project, and if they like one of its milestones. Each entry
 * keeps the hour cost of the day it was logged, so a raise later doesn't
 * reprice old work. An hour costs what the employee's record says, or, left
 * blank, their salary worked out: a monthly salary over 208 hours (48 a week
 * for 52 weeks over 12 months), a daily wage over 8.
 *
 * This costs a project; it pays nobody. Payroll is still the payslip.
 */
class Timesheets
{
    public const MONTHLY_HOURS = 208;

    public const DAILY_HOURS = 8;

    /** What an hour of theirs costs: their own figure, or their salary worked out. */
    public static function hourCost(Employee $employee): float
    {
        if ($employee->hourly_cost !== null) {
            return round((float) $employee->hourly_cost, 2);
        }

        return round((float) $employee->rate / ($employee->salary_type === SalaryType::Daily ? self::DAILY_HOURS : self::MONTHLY_HOURS), 2);
    }

    /** Sets (or, blank, clears back to the salary) what an hour of theirs costs. */
    public static function setHourCost(Employee $employee, mixed $cost): void
    {
        if (blank($cost)) {
            $employee->update(['hourly_cost' => null]);

            return;
        }

        if (! is_numeric($cost) || (float) $cost < 0 || (float) $cost > 99999999) {
            throw ValidationException::withMessages(['hourlyCost' => 'Enter what an hour costs, or leave it blank to work it out from the salary.']);
        }

        $employee->update(['hourly_cost' => round((float) $cost, 2)]);
    }

    public static function log(int $shopId, int $employeeId, int $projectId, ?int $milestoneId, string $workedOn, mixed $hours, ?string $note, ?int $userId): Timesheet
    {
        $employee = Employee::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->find($employeeId)
            ?? throw ValidationException::withMessages(['employeeId' => 'Choose who worked.']);
        $project = Project::withoutGlobalScopes()->where('shop_id', $shopId)->find($projectId)
            ?? throw ValidationException::withMessages(['projectId' => 'Choose the project.']);

        if (! $project->isActive()) {
            throw ValidationException::withMessages(['projectId' => 'This project is '.strtolower($project->status->label()).', so no more hours go on it.']);
        }

        if ($milestoneId !== null && ! ProjectMilestone::withoutGlobalScopes()->where('project_id', $project->id)->whereKey($milestoneId)->exists()) {
            throw ValidationException::withMessages(['milestoneId' => 'Choose one of the milestones of this project.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $workedOn) || $workedOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['workedOn' => 'Enter the day worked, today or earlier.']);
        }

        if (! is_numeric($hours) || round((float) $hours, 2) <= 0 || (float) $hours > 24) {
            throw ValidationException::withMessages(['hours' => 'Enter the hours, up to 24.']);
        }

        return DB::transaction(function () use ($shopId, $employee, $project, $milestoneId, $workedOn, $hours, $note, $userId) {
            $already = (float) Timesheet::withoutGlobalScopes()->where('employee_id', $employee->id)->where('worked_on', $workedOn)->lockForUpdate()->sum('hours');

            if ($already + (float) $hours > 24) {
                throw ValidationException::withMessages(['hours' => $employee->name.' already has '.rtrim(rtrim(number_format($already, 2), '0'), '.').' hours on that day.']);
            }

            return Timesheet::create([
                'shop_id' => $shopId,
                'employee_id' => $employee->id,
                'project_id' => $project->id,
                'project_milestone_id' => $milestoneId,
                'worked_on' => $workedOn,
                'hours' => round((float) $hours, 2),
                'hourly_cost' => self::hourCost($employee),
                'note' => filled($note) ? mb_substr(trim((string) $note), 0, 255) : null,
                'user_id' => $userId,
            ]);
        });
    }

    /** An entry made by mistake, while its project is still open. */
    public static function remove(Timesheet $entry): void
    {
        if (! Project::withoutGlobalScopes()->findOrFail($entry->project_id)->isActive()) {
            throw ValidationException::withMessages(['timesheet' => 'Its project is closed, so its hours stay as they are.']);
        }

        $entry->delete();
    }
}
