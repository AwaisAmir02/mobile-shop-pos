<?php

namespace App\Actions;

use App\Enums\MaintenanceJobStatus;
use App\Models\Employee;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePlan;
use App\Models\RoutingStep;
use App\Models\WorkCentre;
use App\Models\WorkCentreClosure;
use App\Support\BatchExpiry;
use Illuminate\Validation\ValidationException;

/**
 * The machine and line register: what each can do in a day, on which days,
 * with how many people, who runs it, and the days it or the factory is shut.
 */
final class WorkCentres
{
    /**
     * @param  array{code?: mixed, name?: mixed, hoursPerDay?: mixed, workingDays?: mixed, crew?: mixed, headcount?: mixed, note?: mixed}  $fields
     */
    public static function save(int $shopId, ?WorkCentre $centre, array $fields): WorkCentre
    {
        $code = mb_strtoupper(trim((string) ($fields['code'] ?? '')));
        $name = mb_substr(trim((string) ($fields['name'] ?? '')), 0, 100);

        if ($code === '' || mb_strlen($code) > 30) {
            throw ValidationException::withMessages(['code' => 'Give it a short code, like CNC-1.']);
        }

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name the machine or line.']);
        }

        if (WorkCentre::withoutGlobalScopes()->where('shop_id', $shopId)->where('code', $code)->when($centre, fn ($q) => $q->whereKeyNot($centre->id))->exists()) {
            throw ValidationException::withMessages(['code' => 'There is already a '.$code.'.']);
        }

        $hours = $fields['hoursPerDay'] ?? null;

        if (! is_numeric($hours) || (float) $hours <= 0 || (float) $hours > 24) {
            throw ValidationException::withMessages(['hoursPerDay' => 'Enter the hours it runs in a day, up to 24.']);
        }

        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($fields['workingDays'] ?? [])), fn (int $day) => $day >= 1 && $day <= 7)));
        sort($days);

        if ($days === []) {
            throw ValidationException::withMessages(['workingDays' => 'Tick the days it works.']);
        }

        $crew = self::people($fields['crew'] ?? null, 'crew', 1);
        $headcount = blank($fields['headcount'] ?? null) ? null : self::people($fields['headcount'], 'headcount', 0);
        $attributes = [
            'code' => $code, 'name' => $name, 'hours_per_day' => round((float) $hours, 2), 'working_days' => $days, 'crew' => $crew, 'headcount' => $headcount,
            'note' => filled($fields['note'] ?? null) ? mb_substr(trim((string) $fields['note']), 0, 255) : null,
        ];

        if ($centre !== null) {
            $centre->update($attributes);

            return $centre;
        }

        return WorkCentre::create($attributes + ['shop_id' => $shopId]);
    }

    /** Archives a centre no routing, schedule or open job uses any more. */
    public static function archive(WorkCentre $centre): void
    {
        if (RoutingStep::withoutGlobalScopes()->where('work_centre_id', $centre->id)->exists()) {
            throw ValidationException::withMessages(['archive' => 'Take '.$centre->code.' off the routings that use it first.']);
        }

        if (MaintenancePlan::withoutGlobalScopes()->where('work_centre_id', $centre->id)->whereNull('archived_at')->exists()) {
            throw ValidationException::withMessages(['archive' => 'Remove the maintenance schedules on '.$centre->code.' first.']);
        }

        if (MaintenanceJob::withoutGlobalScopes()->where('work_centre_id', $centre->id)->where('status', MaintenanceJobStatus::Open->value)->exists()) {
            throw ValidationException::withMessages(['archive' => 'Finish or cancel the open maintenance jobs on '.$centre->code.' first.']);
        }

        $centre->update(['archived_at' => now()]);
    }

    /** @param  list<int|string>  $employeeIds  who runs it */
    public static function assignStaff(WorkCentre $centre, array $employeeIds): void
    {
        $ids = Employee::withoutGlobalScopes()->where('shop_id', $centre->shop_id)->whereIn('id', array_map('intval', $employeeIds))->pluck('id')->all();
        $centre->staff()->syncWithPivotValues($ids, ['shop_id' => $centre->shop_id]);
    }

    /** Shuts one centre, or the whole factory when $centre is null, for a day. */
    public static function close(int $shopId, ?WorkCentre $centre, mixed $date, ?string $reason): WorkCentreClosure
    {
        if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < BatchExpiry::today()) {
            throw ValidationException::withMessages(['closedOn' => 'Enter a day, today or later.']);
        }

        return WorkCentreClosure::firstOrCreate(
            ['shop_id' => $shopId, 'work_centre_id' => $centre?->id, 'closed_on' => $date],
            ['reason' => filled($reason) ? mb_substr(trim($reason), 0, 120) : null],
        );
    }

    private static function people(mixed $value, string $key, int $min): int
    {
        if (! is_numeric($value) || (int) $value != $value || (int) $value < $min || (int) $value > 500) {
            throw ValidationException::withMessages([$key => 'Enter a whole number of people'.($min > 0 ? ', at least '.$min : '').'.']);
        }

        return (int) $value;
    }
}
