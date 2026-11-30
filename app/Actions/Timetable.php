<?php

namespace App\Actions;

use App\Enums\TimetableSchedule;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Employee;
use App\Models\SectionSubject;
use App\Models\Shop;
use App\Models\TimetablePeriod;
use App\Models\TimetableSlot;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The weekly timetable (Education group P2): for each section, Monday to
 * Saturday, which subject each period is and who teaches it. Its own thing,
 * not Appointments: a timetable is a grid that repeats every week, not
 * dated bookings.
 *
 * Periods come from the school's bell schedule; with "Friday timetable" on,
 * Friday has its own (shorter) periods. A cell's teacher defaults to the
 * subject's teacher for that section (SectionSubject).
 *
 * The one check: a teacher can't be in two places at once. A cell is refused
 * when its teacher already has another cell, or an academy batch, on that
 * weekday at an overlapping time (teacherClash). Classrooms aren't tracked.
 */
class Timetable
{
    public const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday'];

    public static function scheduleFor(Shop $shop, int $weekday): TimetableSchedule
    {
        return $weekday === 5 && $shop->friday_timetable ? TimetableSchedule::Friday : TimetableSchedule::Weekday;
    }

    /**
     * Saves a bell schedule: rows in order (the first is period 1). Periods
     * beyond the new count are removed with their cells.
     *
     * @param  list<array{starts_at: mixed, ends_at: mixed, is_break?: mixed}>  $rows
     */
    public static function savePeriods(int $shopId, TimetableSchedule $schedule, array $rows): void
    {
        $clean = [];
        $previousEnd = null;

        foreach (array_values($rows) as $i => $row) {
            $start = self::time($row['starts_at'] ?? null);
            $end = self::time($row['ends_at'] ?? null);

            if ($start === null || $end === null || $start >= $end) {
                throw ValidationException::withMessages(['periods.'.$i => 'Period '.($i + 1).' needs a start time before its end time.']);
            }

            if ($previousEnd !== null && $start < $previousEnd) {
                throw ValidationException::withMessages(['periods.'.$i => 'Period '.($i + 1).' starts before the one above it ends.']);
            }

            $clean[] = ['number' => $i + 1, 'starts_at' => $start, 'ends_at' => $end, 'is_break' => (bool) ($row['is_break'] ?? false)];
            $previousEnd = $end;
        }

        DB::transaction(function () use ($shopId, $schedule, $clean) {
            foreach ($clean as $row) {
                $period = TimetablePeriod::withoutGlobalScopes()->firstOrNew(['shop_id' => $shopId, 'schedule' => $schedule->value, 'number' => $row['number']]);
                $period->shop_id = $shopId;
                $period->fill($row)->save();

                if ($row['is_break']) {
                    TimetableSlot::withoutGlobalScopes()->where('timetable_period_id', $period->id)->delete();
                }
            }

            TimetablePeriod::withoutGlobalScopes()->where('shop_id', $shopId)->where('schedule', $schedule->value)->where('number', '>', count($clean))->delete();
        });
    }

    /** @return Collection<int, TimetablePeriod> */
    public static function periods(int $shopId, TimetableSchedule $schedule): Collection
    {
        return TimetablePeriod::withoutGlobalScopes()->where('shop_id', $shopId)->where('schedule', $schedule->value)->orderBy('number')->get();
    }

    /**
     * Fills one cell. The teacher is the subject's teacher in this section
     * unless another is chosen; a clash with that teacher's other classes is
     * refused.
     */
    public static function place(ClassSection $section, int $weekday, int $periodId, int $subjectId, ?int $employeeId = null): TimetableSlot
    {
        $shop = Shop::findOrFail($section->shop_id);

        if (! array_key_exists($weekday, self::WEEKDAYS)) {
            throw ValidationException::withMessages(['slot' => 'Choose a day from Monday to Saturday.']);
        }

        $period = TimetablePeriod::withoutGlobalScopes()->where('shop_id', $section->shop_id)->whereKey($periodId)->first();

        if ($period === null || $period->schedule !== self::scheduleFor($shop, $weekday)) {
            throw ValidationException::withMessages(['slot' => 'That period isn\'t on '.self::WEEKDAYS[$weekday].'\'s bell schedule.']);
        }

        if ($period->is_break) {
            throw ValidationException::withMessages(['slot' => 'That period is a break.']);
        }

        $taught = SectionSubject::withoutGlobalScopes()->where('class_section_id', $section->id)->where('subject_id', $subjectId)->first();

        if ($taught === null) {
            throw ValidationException::withMessages(['slot' => 'Add that subject to '.$section->label().' first (Classes → Subjects).']);
        }

        $employeeId ??= $taught->employee_id;

        if ($employeeId !== null && ! Employee::withoutGlobalScopes()->where('shop_id', $section->shop_id)->whereKey($employeeId)->exists()) {
            throw ValidationException::withMessages(['slot' => 'Choose one of your staff.']);
        }

        $existing = TimetableSlot::withoutGlobalScopes()->where('class_section_id', $section->id)->where('weekday', $weekday)->where('timetable_period_id', $period->id)->first();

        if ($employeeId !== null && ($clash = self::teacherClash($section->shop_id, $employeeId, $weekday, $period->starts_at, $period->ends_at, ignoreSlotId: $existing?->id)) !== null) {
            throw ValidationException::withMessages(['slot' => $clash]);
        }

        $slot = $existing ?? new TimetableSlot(['class_section_id' => $section->id, 'weekday' => $weekday, 'timetable_period_id' => $period->id]);
        $slot->shop_id = $section->shop_id;
        $slot->fill(['subject_id' => $subjectId, 'employee_id' => $employeeId])->save();

        return $slot;
    }

    public static function clear(ClassSection $section, int $weekday, int $periodId): void
    {
        TimetableSlot::withoutGlobalScopes()->where('class_section_id', $section->id)->where('weekday', $weekday)->where('timetable_period_id', $periodId)->delete();
    }

    /**
     * Why a teacher can't take this time, or null when they are free: another
     * timetable cell or an academy batch on that weekday overlapping it.
     */
    public static function teacherClash(int $shopId, int $employeeId, int $weekday, string $startsAt, string $endsAt, ?int $ignoreSlotId = null, ?int $ignoreBatchId = null): ?string
    {
        $start = self::time($startsAt);
        $end = self::time($endsAt);
        $name = Employee::withoutGlobalScopes()->whereKey($employeeId)->value('name') ?? 'That teacher';
        $day = self::WEEKDAYS[$weekday] ?? Batch::DAYS[$weekday] ?? '';

        $slots = TimetableSlot::withoutGlobalScopes()->with(['period' => fn ($q) => $q->withoutGlobalScopes(), 'section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])])
            ->where('shop_id', $shopId)->where('weekday', $weekday)->where('employee_id', $employeeId)
            ->when($ignoreSlotId !== null, fn ($q) => $q->whereKeyNot($ignoreSlotId))
            ->get();

        foreach ($slots as $slot) {
            if ($slot->period !== null && self::overlaps($start, $end, self::time($slot->period->starts_at), self::time($slot->period->ends_at))) {
                return $name.' already teaches '.$slot->section?->label().' on '.$day.' '.$slot->period->timeLabel().'.';
            }
        }

        $batches = Batch::withoutGlobalScopes()->where('shop_id', $shopId)->where('employee_id', $employeeId)->where('is_active', true)
            ->whereNotNull('starts_at')->whereNotNull('ends_at')
            ->when($ignoreBatchId !== null, fn ($q) => $q->whereKeyNot($ignoreBatchId))
            ->get();

        foreach ($batches as $batch) {
            if (in_array($weekday, array_map('intval', $batch->days ?? []), true) && self::overlaps($start, $end, self::time($batch->starts_at), self::time($batch->ends_at))) {
                return $name.' already teaches the '.$batch->name.' batch on '.$day.' '.$batch->scheduleLabel().'.';
            }
        }

        return null;
    }

    /**
     * A section's week: the days, each day's periods, and the filled cells.
     *
     * @return array{days: array<int, string>, periods: array<int, Collection<int, TimetablePeriod>>, cells: array<string, TimetableSlot>}
     */
    public static function week(ClassSection $section): array
    {
        $shop = Shop::findOrFail($section->shop_id);
        $weekday = self::periods($shop->id, TimetableSchedule::Weekday);
        $friday = $shop->friday_timetable ? self::periods($shop->id, TimetableSchedule::Friday) : $weekday;
        $cells = TimetableSlot::withoutGlobalScopes()->with(['subject' => fn ($q) => $q->withoutGlobalScopes(), 'teacher' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('class_section_id', $section->id)->get()
            ->keyBy(fn (TimetableSlot $s) => $s->weekday.':'.$s->timetable_period_id);

        return [
            'days' => self::WEEKDAYS,
            'periods' => collect(self::WEEKDAYS)->map(fn ($label, $day) => $day === 5 ? $friday : $weekday)->all(),
            'cells' => $cells->all(),
        ];
    }

    /**
     * One teacher's week, for their own printout.
     *
     * @return Collection<int, TimetableSlot> by weekday, then time
     */
    public static function teacherWeek(int $shopId, int $employeeId): Collection
    {
        return TimetableSlot::withoutGlobalScopes()->with(['period' => fn ($q) => $q->withoutGlobalScopes(), 'subject' => fn ($q) => $q->withoutGlobalScopes(), 'section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])])
            ->where('shop_id', $shopId)->where('employee_id', $employeeId)->get()
            ->sortBy(fn (TimetableSlot $s) => $s->weekday.'|'.$s->period?->starts_at)
            ->values();
    }

    /**
     * Every teacher in two places at once, as it stands now (a changed bell
     * time can create one after the cells were placed).
     *
     * @return list<string>
     */
    public static function clashes(int $shopId): array
    {
        $found = [];
        $slots = TimetableSlot::withoutGlobalScopes()->where('shop_id', $shopId)->whereNotNull('employee_id')->orderBy('id')->get();

        foreach ($slots as $slot) {
            $period = TimetablePeriod::withoutGlobalScopes()->find($slot->timetable_period_id);
            $clash = $period ? self::teacherClash($shopId, (int) $slot->employee_id, $slot->weekday, $period->starts_at, $period->ends_at, ignoreSlotId: $slot->id) : null;

            if ($clash !== null) {
                $found[$clash] = $clash;
            }
        }

        return array_values($found);
    }

    protected static function overlaps(?string $aStart, ?string $aEnd, ?string $bStart, ?string $bEnd): bool
    {
        return $aStart !== null && $aEnd !== null && $bStart !== null && $bEnd !== null && $aStart < $bEnd && $bStart < $aEnd;
    }

    /** "08:00:00" from "8:00", "08:00" or "08:00:00"; null when it isn't a time. */
    public static function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', trim($value))) {
            return null;
        }

        try {
            return Carbon::createFromFormat(strlen(trim($value)) > 5 ? 'H:i:s' : 'H:i', trim($value))->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
