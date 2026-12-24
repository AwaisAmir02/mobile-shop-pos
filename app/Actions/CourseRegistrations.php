<?php

namespace App\Actions;

use App\Enums\AcademicMode;
use App\Enums\CourseStatus;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Models\Shop;
use App\Models\Student;
use App\Models\Subject;
use App\Support\GradePoints;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who takes which course in a semester, and their marks. Only students of a
 * class taught in semesters register; annual classes keep their fixed
 * subjects. A section can be registered for its core courses in one go,
 * then each student's list changed for electives and repeats. A course the
 * student took in an earlier semester is marked a repeat; in CGPA only the
 * better of the attempts counts (App\ReportQueries\AcademicRecord).
 *
 * Credit hours are copied onto the registration, so changing a course later
 * never changes a past semester. Each change tells SemesterFees, which bills
 * a course added after the semester's voucher was paid.
 */
class CourseRegistrations
{
    public const MAX_COURSES = 12;

    /** Active students of every class in semesters. */
    public static function students(int $shopId): Builder
    {
        return Student::withoutGlobalScopes()->where('students.shop_id', $shopId)
            ->where('students.status', StudentStatus::Active->value)
            ->whereHas('section.schoolClass', fn ($q) => $q->where('academic_mode', AcademicMode::Semester->value));
    }

    public static function inSemesterClass(Student $student): bool
    {
        $student->loadMissing('section.schoolClass');

        return (bool) $student->section?->schoolClass?->inSemesters();
    }

    /**
     * Sets one student's courses for the semester: ticked ones are added,
     * the rest removed (one with marks can't be: withdraw it instead).
     *
     * @param  list<int>  $subjectIds
     * @return array{added: float, removed: float} credit hours
     */
    public static function setCourses(Semester $semester, Student $student, array $subjectIds, ?int $userId): array
    {
        self::assertOpen($semester);

        if (! $student->isActive() || ! self::inSemesterClass($student)) {
            throw ValidationException::withMessages(['courses' => 'Only a studying student of a class taught in semesters registers courses.']);
        }

        $subjects = self::courses($semester->shop_id, $subjectIds);

        if ($subjects->count() > self::MAX_COURSES) {
            throw ValidationException::withMessages(['courses' => 'At most '.self::MAX_COURSES.' courses in a semester.']);
        }

        $result = DB::transaction(function () use ($semester, $student, $subjects, $userId) {
            $current = CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
                ->where('student_id', $student->id)->lockForUpdate()->get()->keyBy('subject_id')->toBase();
            $removed = 0.0;

            foreach ($current->except($subjects->keys()->all()) as $row) {
                if ($row->marks !== null) {
                    $name = $subjects->get($row->subject_id)?->name ?? Subject::withoutGlobalScopes()->find($row->subject_id)?->name;

                    throw ValidationException::withMessages(['courses' => ($name ?? 'A course').' has marks, so it can\'t be removed. Withdraw it instead.']);
                }

                $removed += $row->isWithdrawn() ? 0 : (float) $row->credit_hours;
                $row->delete();
            }

            $added = 0.0;

            foreach ($subjects->except($current->keys()->all()) as $subject) {
                self::add($semester, $student, $subject, $userId);
                $added += $subject->creditHours();
            }

            return ['added' => round($added, 1), 'removed' => round($removed, 1)];
        });

        SemesterFees::coursesChanged($semester, $student, $result['added'], $result['removed'], $userId);

        return $result;
    }

    /**
     * Registers every studying student of a section for these courses (the
     * core ones), leaving what each already has.
     *
     * @param  list<int>  $subjectIds
     * @return int registrations added
     */
    public static function registerSection(Semester $semester, ClassSection $section, array $subjectIds, ?int $userId): int
    {
        self::assertOpen($semester);

        if (! $section->schoolClass?->inSemesters()) {
            throw ValidationException::withMessages(['bulkCourses' => 'That class isn\'t taught in semesters.']);
        }

        $subjects = self::courses($semester->shop_id, $subjectIds);

        if ($subjects->isEmpty()) {
            throw ValidationException::withMessages(['bulkCourses' => 'Tick at least one course.']);
        }

        $count = 0;

        foreach ($section->students()->get() as $student) {
            [$rows, $credits] = DB::transaction(function () use ($semester, $student, $subjects, $userId) {
                $have = CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
                    ->where('student_id', $student->id)->lockForUpdate()->pluck('subject_id')->all();
                $missing = $subjects->except($have);

                foreach ($missing as $subject) {
                    self::add($semester, $student, $subject, $userId);
                }

                return [$missing->count(), round($missing->sum(fn (Subject $s) => $s->creditHours()), 1)];
            });

            if ($rows > 0) {
                $count += $rows;
                SemesterFees::coursesChanged($semester, $student, $credits, 0.0, $userId);
            }
        }

        return $count;
    }

    /** Withdrawn (W) or back to registered; a withdrawn course stays on the transcript but out of GPA. */
    public static function setWithdrawn(CourseRegistration $row, bool $withdrawn): void
    {
        self::assertOpen($row->semester);
        $row->forceFill(['status' => $withdrawn ? CourseStatus::Withdrawn : CourseStatus::Registered])->save();
    }

    /**
     * Marks out of 100 for one course's students; blank clears them. The grade
     * shown follows from the college's table now and is fixed on publishing.
     *
     * @param  array<int, mixed>  $marks  registration id => marks
     */
    public static function saveMarks(Semester $semester, Subject $subject, array $marks, ?int $userId): int
    {
        self::assertOpen($semester);
        $bands = GradePoints::bandsFor(Shop::findOrFail($semester->shop_id));
        $rows = CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
            ->where('subject_id', $subject->id)->whereIn('id', array_map('intval', array_keys($marks)))->get()->keyBy('id');
        $saved = 0;

        foreach ($marks as $id => $value) {
            $row = $rows->get((int) $id);

            if ($row === null) {
                continue;
            }

            $value = is_string($value) ? trim($value) : $value;

            if ($value !== '' && $value !== null && (! is_numeric($value) || (float) $value < 0 || (float) $value > 100)) {
                throw ValidationException::withMessages(['marks.'.$id => 'Marks go from 0 to 100.']);
            }

            $mark = $value === '' || $value === null ? null : round((float) $value, 2);
            $grade = $mark === null ? null : GradePoints::gradeFor($mark, $bands);
            $row->forceFill(['marks' => $mark, 'grade' => $grade['grade'] ?? null, 'grade_points' => $grade['points'] ?? null, 'user_id' => $userId])->save();
            $saved++;
        }

        return $saved;
    }

    /** @return Collection<int, Subject> keyed by id */
    protected static function courses(int $shopId, array $subjectIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $subjectIds)));
        // A plain collection keyed by id: an Eloquent one's except() goes by model key, not array key.
        $subjects = Subject::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $ids)->get()->keyBy('id')->toBase();

        if ($subjects->count() !== count($ids)) {
            throw ValidationException::withMessages(['courses' => 'Choose your own courses.']);
        }

        $noCredits = $subjects->first(fn (Subject $s) => $s->creditHours() <= 0);

        if ($noCredits !== null) {
            throw ValidationException::withMessages(['courses' => $noCredits->name.' has no credit hours yet. Set them under Classes → Subjects.']);
        }

        return $subjects;
    }

    protected static function add(Semester $semester, Student $student, Subject $subject, ?int $userId): CourseRegistration
    {
        $repeat = CourseRegistration::withoutGlobalScopes()
            ->join('semesters', 'semesters.id', '=', 'course_registrations.semester_id')
            ->where('course_registrations.student_id', $student->id)
            ->where('course_registrations.subject_id', $subject->id)
            ->where('course_registrations.status', CourseStatus::Registered->value)
            ->where('semesters.starts_on', '<', $semester->starts_on->toDateString())
            ->exists();

        $row = new CourseRegistration([
            'semester_id' => $semester->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'credit_hours' => $subject->creditHours(),
            'is_repeat' => $repeat,
            'user_id' => $userId,
        ]);
        $row->shop_id = $semester->shop_id;
        $row->save();

        return $row;
    }

    protected static function assertOpen(?Semester $semester): void
    {
        if ($semester === null || $semester->isPublished()) {
            throw ValidationException::withMessages(['courses' => 'This semester\'s results are published. Reopen it to change courses or marks.']);
        }
    }
}
