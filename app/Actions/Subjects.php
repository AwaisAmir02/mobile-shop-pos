<?php

namespace App\Actions;

use App\Models\ClassSection;
use App\Models\Employee;
use App\Models\SectionSubject;
use App\Models\Subject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Subjects (Education group P2) and who teaches each in each section
 * (SectionSubject). That one table is what the timetable fills its cells
 * from, what limits a teacher's marks entry to their own subjects
 * (ClassScope::subjectIdsFor), and, where the school shares tuition, whose
 * share of a section's tuition each teacher earns (FeeShares).
 */
class Subjects
{
    /** Given to every new school and college; an academy names its own. */
    public const STARTERS = ['English', 'Urdu', 'Mathematics', 'Science', 'Islamiat', 'Social Studies', 'Computer'];

    /** @param  array{name?: mixed, pass_percent?: mixed, code?: mixed, credit_hours?: mixed}  $fields  code and credit hours left out keep theirs */
    public static function save(int $shopId, array $fields, ?Subject $subject = null): Subject
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:60', Rule::unique('subjects', 'name')->where('shop_id', $shopId)->ignore($subject?->id)],
            'pass_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'code' => ['nullable', 'string', 'max:20'],
            'credit_hours' => ['nullable', 'numeric', 'min:0', 'max:12'],
        ], ['name.unique' => 'There is already a subject with that name.', 'credit_hours.max' => 'Credit hours go up to 12.'])->validate();

        $subject ??= new Subject;
        $subject->shop_id = $shopId;
        $subject->fill([
            'name' => trim($data['name']),
            'pass_percent' => round((float) ($data['pass_percent'] ?? Subject::DEFAULT_PASS_PERCENT), 2),
        ]);

        // A course code and credit hours, for a college's semester courses.
        if (array_key_exists('code', $fields)) {
            $subject->code = trim((string) ($data['code'] ?? '')) ?: null;
        }

        if (array_key_exists('credit_hours', $fields)) {
            $hours = $data['credit_hours'] ?? null;
            $subject->credit_hours = $hours === null || $hours === '' || (float) $hours <= 0 ? null : round((float) $hours * 2) / 2;
        }

        if (! $subject->exists) {
            $subject->sort_order = (int) Subject::withoutGlobalScopes()->where('shop_id', $shopId)->max('sort_order') + 1;
        }

        $subject->save();

        return $subject;
    }

    /** A subject in use (on a paper, a batch or a timetable) can't be removed: its history would lose its name. */
    public static function remove(Subject $subject): void
    {
        $used = DB::table('exam_papers')->where('subject_id', $subject->id)->exists()
            || DB::table('batches')->where('subject_id', $subject->id)->exists()
            || DB::table('timetable_slots')->where('subject_id', $subject->id)->exists()
            || DB::table('course_registrations')->where('subject_id', $subject->id)->exists();

        if ($used) {
            throw ValidationException::withMessages(['subject' => $subject->name.' is used on exams, batches, courses or the timetable, so it stays.']);
        }

        DB::transaction(function () use ($subject) {
            SectionSubject::withoutGlobalScopes()->where('subject_id', $subject->id)->delete();
            $subject->delete();
        });
    }

    /**
     * A section's subjects and their teachers in one save: subject id =>
     * [employee_id, share_percent]. A subject left out stops being taught
     * there (its timetable cells go too).
     *
     * @param  array<int, array{employee_id?: mixed, share_percent?: mixed}>  $rows
     */
    public static function setForSection(ClassSection $section, array $rows): void
    {
        $subjects = Subject::withoutGlobalScopes()->where('shop_id', $section->shop_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $staff = Employee::withoutGlobalScopes()->where('shop_id', $section->shop_id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($section, $rows, $subjects, $staff) {
            $keep = [];

            foreach ($rows as $subjectId => $row) {
                $subjectId = (int) $subjectId;

                if (! in_array($subjectId, $subjects, true)) {
                    continue;
                }

                $employeeId = filled($row['employee_id'] ?? null) ? (int) $row['employee_id'] : null;
                $share = $row['share_percent'] ?? 0;

                if ($employeeId !== null && ! in_array($employeeId, $staff, true)) {
                    throw ValidationException::withMessages(['subjects.'.$subjectId => 'Choose one of your staff.']);
                }

                if ($share !== '' && $share !== null && (! is_numeric($share) || (float) $share < 0 || (float) $share > 100)) {
                    throw ValidationException::withMessages(['subjects.'.$subjectId => 'A share is a percentage from 0 to 100.']);
                }

                SectionSubject::withoutGlobalScopes()->updateOrCreate(
                    ['class_section_id' => $section->id, 'subject_id' => $subjectId],
                    ['shop_id' => $section->shop_id, 'employee_id' => $employeeId, 'share_percent' => round((float) ($share ?: 0), 2)],
                );
                $keep[] = $subjectId;
            }

            SectionSubject::withoutGlobalScopes()->where('class_section_id', $section->id)->whereNotIn('subject_id', $keep)->delete();
            \App\Models\TimetableSlot::withoutGlobalScopes()->where('class_section_id', $section->id)->whereNotIn('subject_id', $keep)->delete();
        });
    }

    public static function createStarters(int $shopId): void
    {
        if (Subject::withoutGlobalScopes()->where('shop_id', $shopId)->exists()) {
            return;
        }

        foreach (self::STARTERS as $i => $name) {
            $subject = new Subject(['name' => $name, 'sort_order' => $i + 1]);
            $subject->shop_id = $shopId;
            $subject->save();
        }
    }
}
