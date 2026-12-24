<?php

namespace App\ReportQueries;

use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\ProjectTask;
use App\Models\Timesheet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An agency's staff utilisation (Company group): for each active staff
 * member over a period, the hours they could have worked (working days times
 * hours a day, from when they joined), the hours logged on timesheets,
 * chargeable and not, what is left idle, and their load: projects worked in
 * the period and tasks open on them now. Hours only, no money: what an hour
 * costs is on Project Profit.
 *
 * Available hours ignore leave and holidays; the working days and the hours
 * a day are chosen on the report, not kept per person.
 */
class StaffUtilisation
{
    public const MAX_DAYS = 366;

    /** @param  list<int>  $workdays  ISO weekdays counted as working (1 Monday to 7) */
    public function __construct(
        protected string $from,
        protected string $to,
        protected float $hoursPerDay = 8.0,
        protected array $workdays = [1, 2, 3, 4, 5, 6],
    ) {}

    /**
     * @return list<array{employee: Employee, available: float, logged: float, chargeable: float, other: float, idle: float,
     *     utilisation: ?float, billable: ?float, projects: int, openTasks: int}> busiest first
     */
    public function rows(): array
    {
        $employees = Employee::query()->where('is_active', true)->orderBy('name')->limit(300)->get(['id', 'name', 'designation', 'joined_on']);
        $hours = Timesheet::query()->whereBetween('worked_on', [$this->from, $this->to])->whereIn('employee_id', $employees->modelKeys())
            ->groupBy('employee_id')
            ->selectRaw('employee_id, SUM(hours) as logged, SUM(CASE WHEN is_chargeable THEN hours ELSE 0 END) as chargeable, '
                .'COUNT(DISTINCT project_id) as projects')
            ->get()->keyBy('employee_id');
        $tasks = ProjectTask::query()->whereIn('employee_id', $employees->modelKeys())->where('status', '!=', TaskStatus::Done->value)
            ->groupBy('employee_id')->select('employee_id', DB::raw('COUNT(*) as open'))->pluck('open', 'employee_id');

        return $employees->map(function (Employee $employee) use ($hours, $tasks) {
            $row = $hours->get($employee->id);
            $available = round($this->workingDays($employee->joined_on?->toDateString()) * $this->hoursPerDay, 2);
            $logged = round((float) ($row->logged ?? 0), 2);
            $chargeable = round((float) ($row->chargeable ?? 0), 2);

            return [
                'employee' => $employee,
                'available' => $available,
                'logged' => $logged,
                'chargeable' => $chargeable,
                'other' => round($logged - $chargeable, 2),
                'idle' => round(max(0, $available - $logged), 2),
                'utilisation' => $available > 0 ? round($logged / $available * 100, 1) : null,
                'billable' => $available > 0 ? round($chargeable / $available * 100, 1) : null,
                'projects' => (int) ($row->projects ?? 0),
                'openTasks' => (int) ($tasks[$employee->id] ?? 0),
            ];
        })->sortByDesc('logged')->values()->all();
    }

    /** @param  list<array<string, mixed>>  $rows */
    public function totals(array $rows): array
    {
        $sum = fn (string $key) => round((float) array_sum(array_column($rows, $key)), 2);
        $available = $sum('available');

        return [
            'available' => $available, 'logged' => $sum('logged'), 'chargeable' => $sum('chargeable'), 'idle' => $sum('idle'),
            'utilisation' => $available > 0 ? round($sum('logged') / $available * 100, 1) : null,
            'billable' => $available > 0 ? round($sum('chargeable') / $available * 100, 1) : null,
        ];
    }

    /** Working days in the period, from the day they joined if that is later. */
    protected function workingDays(?string $joinedOn): int
    {
        $start = CarbonImmutable::parse($joinedOn !== null && $joinedOn > $this->from ? $joinedOn : $this->from);
        $end = CarbonImmutable::parse($this->to);
        $days = 0;

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $days += in_array($day->dayOfWeekIso, $this->workdays, true) ? 1 : 0;
        }

        return $days;
    }
}
