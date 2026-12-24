<?php

namespace App\Actions;

use App\Enums\CourseStatus;
use App\Enums\SemesterStatus;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Models\Shop;
use App\Support\GradePoints;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A college's semesters (EducationTool::Semesters). Courses are registered
 * and marks entered while a semester is Open (CourseRegistrations); publishing
 * grades every course from its marks with the college's grade point table,
 * marks a course with no marks I (incomplete), and from then on the
 * semester counts in CGPA and prints on transcripts. Reopening takes it back
 * out until it is published again, for a correction.
 */
class Semesters
{
    /** @param  array{name?: mixed, starts_on?: mixed, ends_on?: mixed}  $fields */
    public static function save(int $shopId, array $fields, ?Semester $semester = null): Semester
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:60', Rule::unique('semesters', 'name')->where('shop_id', $shopId)->ignore($semester?->id)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
        ], [
            'name.unique' => 'There is already a semester with that name.',
            'ends_on.after' => 'The semester has to end after it starts.',
        ], ['starts_on' => 'start date', 'ends_on' => 'end date'])->validate();

        $semester ??= new Semester;
        $semester->shop_id = $shopId;
        $semester->fill(['name' => trim($data['name']), 'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on']])->save();

        return $semester;
    }

    /** Only an empty semester goes: one with courses or a voucher is part of students' records. */
    public static function remove(Semester $semester): void
    {
        $used = CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)->exists()
            || DB::table('fee_vouchers')->where('semester_id', $semester->id)->exists();

        if ($used) {
            throw ValidationException::withMessages(['semester' => $semester->name.' has courses or fee vouchers, so it stays.']);
        }

        $semester->delete();
    }

    /** @return int how many courses had no marks and were published as incomplete */
    public static function publish(Semester $semester, ?int $userId): int
    {
        if ($semester->isPublished()) {
            throw ValidationException::withMessages(['semester' => 'These results are already published.']);
        }

        return DB::transaction(function () use ($semester, $userId) {
            $bands = GradePoints::bandsFor(Shop::findOrFail($semester->shop_id));
            $incomplete = 0;

            $rows = CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
                ->where('status', CourseStatus::Registered->value)->lockForUpdate()->get();

            foreach ($rows as $row) {
                if ($row->marks === null) {
                    $row->forceFill(['grade' => CourseRegistration::INCOMPLETE, 'grade_points' => null])->save();
                    $incomplete++;

                    continue;
                }

                $grade = GradePoints::gradeFor((float) $row->marks, $bands);
                $row->forceFill(['grade' => $grade['grade'], 'grade_points' => $grade['points']])->save();
            }

            $semester->forceFill(['status' => SemesterStatus::Published, 'published_at' => now(), 'published_by' => $userId])->save();

            return $incomplete;
        });
    }

    /** Back to Open, for a correction: the semester leaves CGPA and transcripts until published again. */
    public static function reopen(Semester $semester): void
    {
        if (! $semester->isPublished()) {
            throw ValidationException::withMessages(['semester' => 'This semester is still open.']);
        }

        DB::transaction(function () use ($semester) {
            CourseRegistration::withoutGlobalScopes()->where('semester_id', $semester->id)
                ->where('grade', CourseRegistration::INCOMPLETE)->update(['grade' => null]);
            $semester->forceFill(['status' => SemesterStatus::Open, 'published_at' => null, 'published_by' => null])->save();
        });
    }
}
