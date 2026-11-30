<?php

namespace App\Actions;

use App\Enums\StudentStatus;
use App\Models\Batch;
use App\Models\Employee;
use App\Models\Student;
use App\Models\Subject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Academy batches (Education group P2): a subject taught by one teacher, on
 * set days at a set time, for a monthly fee. A student can be in several;
 * the family's monthly voucher carries one line per batch per child
 * (FeeVouchers::compose), and the teacher earns their share of what is
 * collected for it (FeeShares). A school's classes and sections stay as they
 * are; the same student and family can be in both.
 *
 * A batch meeting at the same time as another of its teacher's batches or
 * timetable periods is refused (Timetable::teacherClash).
 */
class Batches
{
    /** @param  array<string, mixed>  $fields */
    public static function save(int $shopId, array $fields, ?Batch $batch = null): Batch
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:80', Rule::unique('batches', 'name')->where('shop_id', $shopId)->ignore($batch?->id)],
            'subject_id' => ['nullable', Rule::exists('subjects', 'id')->where('shop_id', $shopId)],
            'employee_id' => ['nullable', Rule::exists('employees', 'id')->where('shop_id', $shopId)],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'share_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'days' => ['nullable', 'array'],
            'days.*' => ['integer', 'between:1,7'],
            'starts_at' => ['nullable', 'string'],
            'ends_at' => ['nullable', 'string'],
            'is_active' => ['boolean'],
        ], ['name.unique' => 'There is already a batch with that name.'], ['monthly_fee' => 'monthly fee', 'share_percent' => 'teacher\'s share'])->validate();

        $start = filled($data['starts_at'] ?? null) ? Timetable::time($data['starts_at']) : null;
        $end = filled($data['ends_at'] ?? null) ? Timetable::time($data['ends_at']) : null;

        if (($start === null) !== ($end === null) || ($start !== null && $start >= $end)) {
            throw ValidationException::withMessages(['starts_at' => 'Give both times, the start before the end, or neither.']);
        }

        $days = array_values(array_unique(array_map('intval', $data['days'] ?? [])));
        sort($days);
        $employeeId = filled($data['employee_id'] ?? null) ? (int) $data['employee_id'] : null;
        $active = (bool) ($data['is_active'] ?? true);

        if ($active && $employeeId !== null && $start !== null) {
            foreach ($days as $day) {
                $clash = Timetable::teacherClash($shopId, $employeeId, $day, $start, $end, ignoreBatchId: $batch?->id);

                if ($clash !== null) {
                    throw ValidationException::withMessages(['employee_id' => $clash]);
                }
            }
        }

        $batch ??= new Batch;
        $batch->shop_id = $shopId;
        $batch->fill([
            'name' => trim($data['name']),
            'subject_id' => filled($data['subject_id'] ?? null) ? (int) $data['subject_id'] : null,
            'employee_id' => $employeeId,
            'monthly_fee' => round((float) $data['monthly_fee'], 2),
            'share_percent' => round((float) ($data['share_percent'] ?? 0), 2),
            'days' => $days === [] ? null : $days,
            'starts_at' => $start,
            'ends_at' => $end,
            'is_active' => $active,
        ])->save();

        return $batch;
    }

    /** A batch anyone was ever billed for stays (switch it off); its lines keep their name on the vouchers. */
    public static function remove(Batch $batch): void
    {
        if (DB::table('sale_items')->where('batch_id', $batch->id)->exists()) {
            throw ValidationException::withMessages(['batch' => $batch->name.' has been billed, so it stays. Switch it off instead.']);
        }

        $batch->delete();
    }

    /** Adds a student to a batch from a date (again, if they had left it). */
    public static function enroll(Batch $batch, Student $student, string $joinedOn): void
    {
        if ($student->shop_id !== $batch->shop_id || $student->status !== StudentStatus::Active) {
            throw ValidationException::withMessages(['student' => 'Choose a student studying here.']);
        }

        $on = self::date($joinedOn);

        DB::table('batch_students')->updateOrInsert(
            ['batch_id' => $batch->id, 'student_id' => $student->id],
            ['shop_id' => $batch->shop_id, 'joined_on' => $on, 'left_on' => null, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** The student leaves the batch: billed up to that month, not after. */
    public static function leave(Batch $batch, Student $student, string $leftOn): void
    {
        DB::table('batch_students')->where('batch_id', $batch->id)->where('student_id', $student->id)->whereNull('left_on')
            ->update(['left_on' => self::date($leftOn), 'updated_at' => now()]);
    }

    /** A student who leaves the academy leaves all their batches. */
    public static function leaveAll(Student $student, string $leftOn): void
    {
        DB::table('batch_students')->where('student_id', $student->id)->whereNull('left_on')->update(['left_on' => self::date($leftOn), 'updated_at' => now()]);
    }

    /**
     * The batches a student is billed for in a month: joined by its end and
     * not left before it began.
     *
     * @return \Illuminate\Support\Collection<int, Batch>
     */
    public static function billedIn(Student $student, CarbonImmutable $month): \Illuminate\Support\Collection
    {
        $ids = DB::table('batch_students')->where('student_id', $student->id)
            ->where('joined_on', '<=', $month->endOfMonth()->toDateString())
            ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $month->startOfMonth()->toDateString()))
            ->pluck('batch_id');

        return Batch::withoutGlobalScopes()->whereIn('id', $ids)->where('is_active', true)->orderBy('name')->orderBy('id')->get();
    }

    /** "Physics · MDCAT evening", the line's name on a voucher (never the child's). */
    public static function lineName(Batch $batch): string
    {
        $subject = $batch->subject_id !== null ? Subject::withoutGlobalScopes()->whereKey($batch->subject_id)->value('name') : null;

        return $subject !== null && ! str_contains(mb_strtolower($batch->name), mb_strtolower($subject)) ? $subject.' · '.$batch->name : $batch->name;
    }

    protected static function date(string $value): string
    {
        try {
            return CarbonImmutable::parse($value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['joinedOn' => 'Choose the date.']);
        }
    }

    /** For the teacher picker. */
    public static function teachers(int $shopId): \Illuminate\Support\Collection
    {
        return Employee::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->orderBy('name')->get();
    }
}
