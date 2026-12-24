<?php

namespace App\ReportQueries;

use App\Enums\SemesterStatus;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Models\Student;
use Illuminate\Support\Collection;

/**
 * A semester student's record: the one calculation the student's page, the
 * semester's results and the transcript all ask.
 *
 * - Semester GPA: grade points times credit hours over the credit hours, for
 *   that semester's graded courses as taken (W and I left out; F counts, at
 *   0 points).
 * - CGPA: the same over every published semester so far, but a course taken
 *   more than once counts only its better attempt (the later one on a tie).
 *   The other attempt stays on the transcript, marked as not counted.
 * - Credit hours attempted are those counted in CGPA; earned are those
 *   counted with more than 0 points.
 *
 * Only published semesters count, unless the caller asks to include an open
 * one (the semester's own results screen, before publishing).
 */
class AcademicRecord
{
    /**
     * @return array{semesters: list<array>, cgpa: ?float, attempted: float, earned: float}
     */
    public static function forStudent(Student $student, ?Semester $includeOpen = null): array
    {
        $rows = self::rows([$student->id], $includeOpen)->get($student->id, collect());

        return self::summarise($rows);
    }

    /**
     * GPA and CGPA through this semester for each of these students.
     *
     * @param  list<int>  $studentIds
     * @return array<int, array{gpa: ?float, cgpa: ?float, credits: float, courses: int}>
     */
    public static function forSemester(Semester $semester, array $studentIds): array
    {
        $byStudent = self::rows($studentIds, $semester->isPublished() ? null : $semester, $semester->starts_on->toDateString());
        $out = [];

        foreach ($studentIds as $id) {
            $record = self::summarise($byStudent->get($id, collect()));
            $entry = collect($record['semesters'])->firstWhere('semester.id', $semester->id);
            $out[$id] = [
                'gpa' => $entry['gpa'] ?? null,
                'cgpa' => $entry['cgpa'] ?? null,
                'credits' => $entry['registered'] ?? 0.0,
                'courses' => $entry ? count($entry['courses']) : 0,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, CourseRegistration>  $rows  one student's, ordered by semester
     * @return array{semesters: list<array>, cgpa: ?float, attempted: float, earned: float}
     */
    public static function summarise(Collection $rows): array
    {
        $semesters = [];
        $best = [];

        foreach ($rows->groupBy('semester_id') as $semesterRows) {
            $semester = $semesterRows->first()->semester;

            foreach ($semesterRows->filter(fn (CourseRegistration $r) => $r->counts()) as $row) {
                $held = $best[$row->subject_id] ?? null;

                if ($held === null || (float) $row->grade_points >= (float) $held->grade_points) {
                    $best[$row->subject_id] = $row;
                }
            }

            $counted = collect($best);
            $semesters[] = [
                'semester' => $semester,
                'rows' => $semesterRows->values(),
                'registered' => round((float) $semesterRows->reject(fn ($r) => $r->isWithdrawn())->sum('credit_hours'), 1),
                'gpa' => self::average($semesterRows->filter(fn (CourseRegistration $r) => $r->counts())),
                'cgpa' => self::average($counted),
                'attempted' => self::credits($counted),
                'earned' => self::credits($counted->filter(fn ($r) => (float) $r->grade_points > 0)),
            ];
        }

        // Each row knows, at the end, whether it is the attempt CGPA counts.
        $countedIds = collect($best)->map->id->flip();

        foreach ($semesters as $i => $entry) {
            $semesters[$i]['courses'] = $entry['rows']->map(fn (CourseRegistration $r) => [
                'row' => $r,
                'counted' => $r->counts() && $countedIds->has($r->id),
                'superseded' => $r->counts() && ! $countedIds->has($r->id),
            ])->all();
            unset($semesters[$i]['rows']);
        }

        $last = $semesters === [] ? null : $semesters[count($semesters) - 1];

        return [
            'semesters' => $semesters,
            'cgpa' => $last['cgpa'] ?? null,
            'attempted' => $last['attempted'] ?? 0.0,
            'earned' => $last['earned'] ?? 0.0,
        ];
    }

    /**
     * Registrations of these students in published semesters (and the open
     * one asked for), oldest semester first, grouped by student.
     *
     * @return Collection<int, Collection<int, CourseRegistration>>
     */
    protected static function rows(array $studentIds, ?Semester $includeOpen, ?string $through = null): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return CourseRegistration::withoutGlobalScopes()
            ->with(['semester' => fn ($q) => $q->withoutGlobalScopes(), 'subject' => fn ($q) => $q->withoutGlobalScopes()])
            ->join('semesters', 'semesters.id', '=', 'course_registrations.semester_id')
            ->whereIn('course_registrations.student_id', $studentIds)
            ->where(fn ($q) => $q->where('semesters.status', SemesterStatus::Published->value)
                ->when($includeOpen !== null, fn ($q) => $q->orWhere('semesters.id', $includeOpen->id)))
            ->when($through !== null, fn ($q) => $q->where('semesters.starts_on', '<=', $through))
            ->orderBy('semesters.starts_on')->orderBy('semesters.id')->orderBy('course_registrations.id')
            ->select('course_registrations.*')
            ->get()
            ->groupBy('student_id');
    }

    /** @param  Collection<int, CourseRegistration>  $rows */
    protected static function average(Collection $rows): ?float
    {
        $credits = self::credits($rows);

        if ($credits <= 0) {
            return null;
        }

        $points = $rows->sum(fn (CourseRegistration $r) => (float) $r->grade_points * (float) $r->credit_hours);

        return round($points / $credits, 2);
    }

    /** @param  Collection<int, CourseRegistration>  $rows */
    protected static function credits(Collection $rows): float
    {
        return round((float) $rows->sum(fn (CourseRegistration $r) => (float) $r->credit_hours), 1);
    }
}
