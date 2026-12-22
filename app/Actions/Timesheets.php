<?php

namespace App\Actions;

use App\Enums\SalaryType;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\Retainer;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Timesheets (Company group P2): hours a staff member (a payroll Employee)
 * worked on a project, and if they like one of its milestones or tasks, or
 * on a retainer. Each entry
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

    /** "7.5": hours as people write them. */
    public static function format(mixed $hours): string
    {
        return rtrim(rtrim(number_format((float) $hours, 2), '0'), '.');
    }

    public static function log(int $shopId, int $employeeId, ?int $projectId, ?int $milestoneId, string $workedOn, mixed $hours, ?string $note, ?int $userId, ?int $taskId = null, ?int $retainerId = null): Timesheet
    {
        if (($projectId === null) === ($retainerId === null)) {
            throw ValidationException::withMessages(['projectId' => 'Choose the project or retainer.']);
        }

        $employee = Employee::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->find($employeeId)
            ?? throw ValidationException::withMessages(['employeeId' => 'Choose who worked.']);
        $work = ($retainerId !== null ? Retainer::withoutGlobalScopes() : Project::withoutGlobalScopes())->where('shop_id', $shopId)->find($retainerId ?? $projectId)
            ?? throw ValidationException::withMessages(['projectId' => $retainerId !== null ? 'Choose the retainer.' : 'Choose the project.']);

        if (! $work->isActive()) {
            throw ValidationException::withMessages(['projectId' => 'This '.($retainerId !== null ? 'retainer' : 'project').' is '.strtolower($work->status->label()).', so no more hours go on it.']);
        }

        if ($milestoneId !== null && ! ProjectMilestone::withoutGlobalScopes()->where('project_id', $projectId ?? 0)->whereKey($milestoneId)->exists()) {
            throw ValidationException::withMessages(['milestoneId' => 'Choose one of the milestones of this project.']);
        }

        if ($taskId !== null && ! ProjectTask::withoutGlobalScopes()->where('project_id', $projectId ?? 0)->whereKey($taskId)->exists()) {
            throw ValidationException::withMessages(['taskId' => 'Choose one of the tasks of this project.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $workedOn) || $workedOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['workedOn' => 'Enter the day worked, today or earlier.']);
        }

        if (! is_numeric($hours) || round((float) $hours, 2) <= 0 || (float) $hours > 24) {
            throw ValidationException::withMessages(['hours' => 'Enter the hours, up to 24.']);
        }

        return DB::transaction(function () use ($shopId, $employee, $projectId, $retainerId, $milestoneId, $taskId, $workedOn, $hours, $note, $userId) {
            if ($retainerId !== null) {
                Retainers::assertHoursOpen($retainerId, $workedOn);
            }

            $already = (float) Timesheet::withoutGlobalScopes()->where('employee_id', $employee->id)->where('worked_on', $workedOn)->lockForUpdate()->sum('hours');

            if ($already + (float) $hours > 24) {
                throw ValidationException::withMessages(['hours' => $employee->name.' already has '.rtrim(rtrim(number_format($already, 2), '0'), '.').' hours on that day.']);
            }

            return Timesheet::create([
                'shop_id' => $shopId,
                'employee_id' => $employee->id,
                'project_id' => $projectId,
                'retainer_id' => $retainerId,
                'project_milestone_id' => $milestoneId,
                'project_task_id' => $taskId,
                'worked_on' => $workedOn,
                'hours' => round((float) $hours, 2),
                'hourly_cost' => self::hourCost($employee),
                'note' => filled($note) ? mb_substr(trim((string) $note), 0, 255) : null,
                'user_id' => $userId,
            ]);
        });
    }

    /** An entry made by mistake, while its project or retainer is still open and before it is billed. */
    public static function remove(Timesheet $entry): void
    {
        DB::transaction(function () use ($entry) {
            $entry = Timesheet::withoutGlobalScopes()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! self::isOpen($entry)) {
                throw ValidationException::withMessages(['timesheet' => $entry->project_hour_bill_id !== null
                    ? 'These hours are on an invoice. Cancel it first to change them.'
                    : 'Its '.($entry->retainer_id !== null ? 'retainer' : 'project').' is closed, so its hours stay as they are.']);
            }

            if ($entry->retainer_id !== null) {
                Retainers::assertHoursOpen($entry->retainer_id, $entry->worked_on->toDateString(), 'timesheet');
            }

            $entry->delete();
        });
    }

    /** Whether it can still be taken out, as far as its own row says. */
    public static function isOpen(Timesheet $entry): bool
    {
        return $entry->project_hour_bill_id === null && (bool) ($entry->retainer_id !== null ? $entry->retainer : $entry->project)?->isActive();
    }
}
