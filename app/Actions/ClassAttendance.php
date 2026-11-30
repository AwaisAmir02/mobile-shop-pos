<?php

namespace App\Actions;

use App\Enums\AttendanceStatus;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Support\ClassScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Student attendance (Education group): the teacher marks a section for a
 * day, Present / Absent / Late / Leave, everyone Present unless changed.
 * Saving again the same day changes the marks; an absence alert already sent
 * isn't sent again (alerted_at stays with the row).
 *
 * Separate from staff attendance and gym check-in on purpose: a child is
 * marked by the teacher per class, not clocked in, and a check-in carries a
 * customer's membership and dues, which a child has neither of.
 * A fingerprint punch or ID card scan (StudentCheckIns) can mark a child
 * Present or Late before the teacher does; the teacher's save always sets
 * the mark (and makes it theirs), and a missing punch is never an absence.
 */
class ClassAttendance
{
    /**
     * The section's register for a day: each student studying in it, with
     * their mark (null = not marked yet).
     *
     * @return Collection<int, array{student: Student, mark: ?StudentAttendance}>
     */
    public static function register(ClassSection $section, string $date): Collection
    {
        $marks = StudentAttendance::withoutGlobalScopes()->where('class_section_id', $section->id)->whereDate('date', $date)->get()->keyBy('student_id');

        return $section->students()->withoutGlobalScopes()->get()
            ->map(fn (Student $student) => ['student' => $student, 'mark' => $marks->get($student->id)]);
    }

    /**
     * Saves the day's marks for a section.
     *
     * @param  array<int, string>  $marks  student id => AttendanceStatus value
     * @return Collection<int, StudentAttendance> the absences saved
     */
    public static function save(ClassSection $section, string $date, array $marks, User $by): Collection
    {
        if (! ClassScope::allows($by, $section->id)) {
            abort(403);
        }

        $day = CarbonImmutable::parse($date, 'Asia/Karachi');

        if ($day->isAfter(CarbonImmutable::now('Asia/Karachi')->endOfDay())) {
            throw ValidationException::withMessages(['date' => 'Attendance can\'t be marked for a day that hasn\'t come yet.']);
        }

        $students = Student::withoutGlobalScopes()->where('class_section_id', $section->id)->where('status', StudentStatus::Active->value)->pluck('id')->all();

        return DB::transaction(function () use ($section, $day, $marks, $by, $students) {
            $absent = collect();

            foreach ($students as $studentId) {
                $status = AttendanceStatus::tryFrom((string) ($marks[$studentId] ?? '')) ?? AttendanceStatus::Present;
                $row = StudentAttendance::withoutGlobalScopes()->firstOrNew(['student_id' => $studentId, 'date' => $day->toDateString()]);
                $row->shop_id = $section->shop_id;
                $row->fill(['class_section_id' => $section->id, 'status' => $status, 'source' => null, 'user_id' => $by->id])->save();

                if ($status === AttendanceStatus::Absent) {
                    $absent->push($row);
                }
            }

            return $absent;
        });
    }

    /**
     * A month's marks per student of a section, for the register grid.
     *
     * @return array{days: list<string>, rows: Collection<int, array{student: Student, marks: array<string, AttendanceStatus>, present: int, absent: int, late: int, leave: int}>}
     */
    public static function month(ClassSection $section, string $month): array
    {
        $first = CarbonImmutable::parse($month.'-01');
        $days = collect(range(1, $first->daysInMonth))->map(fn (int $d) => $first->day($d)->toDateString())->all();
        $marks = StudentAttendance::withoutGlobalScopes()->where('class_section_id', $section->id)
            ->whereBetween('date', [$first->toDateString(), $first->endOfMonth()->toDateString()])->get()->groupBy('student_id');

        $rows = $section->students()->withoutGlobalScopes()->get()->map(function (Student $student) use ($marks) {
            $own = ($marks->get($student->id) ?? collect())->mapWithKeys(fn (StudentAttendance $a) => [$a->date->toDateString() => $a->status]);

            return ['student' => $student, 'marks' => $own->all()] + self::counts($own->values());
        });

        return ['days' => $days, 'rows' => $rows];
    }

    /**
     * One student's marks between two dates, for the parent's view.
     *
     * @return array{present: int, absent: int, late: int, leave: int, absences: list<string>}
     */
    public static function summary(Student $student, string $from, string $to): array
    {
        $marks = StudentAttendance::withoutGlobalScopes()->where('student_id', $student->id)->whereBetween('date', [$from, $to])->orderBy('date')->get();

        return self::counts($marks->pluck('status')) + [
            'absences' => $marks->filter(fn (StudentAttendance $a) => $a->status === AttendanceStatus::Absent)->map(fn (StudentAttendance $a) => $a->date->format('D d M'))->values()->all(),
        ];
    }

    /** @return array{present: int, absent: int, late: int, leave: int} */
    protected static function counts(Collection $statuses): array
    {
        return [
            'present' => $statuses->filter(fn (AttendanceStatus $s) => $s === AttendanceStatus::Present)->count(),
            'absent' => $statuses->filter(fn (AttendanceStatus $s) => $s === AttendanceStatus::Absent)->count(),
            'late' => $statuses->filter(fn (AttendanceStatus $s) => $s === AttendanceStatus::Late)->count(),
            'leave' => $statuses->filter(fn (AttendanceStatus $s) => $s === AttendanceStatus::Leave)->count(),
        ];
    }

    /** The text for a parent about an absence, to send by hand (a wa.me link). */
    public static function absenceText(Student $student, string $date, string $shopName): string
    {
        return 'Assalam o Alaikum, '.$student->name.' was absent from '.$shopName.' today ('.CarbonImmutable::parse($date)->format('D d M Y').'). If this is unexpected, please contact the school.';
    }
}
