<?php

namespace App\Actions;

use App\Enums\AcademicMode;
use App\Enums\EducationTool;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\CourseRegistration;
use App\Models\Employee;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Models\Student;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Classes, their sections and who teaches each section (Education group).
 * A new class gets one section, "A", so a school with no sections never has
 * to think about them; the section's label is then just the class.
 */
class SchoolClasses
{
    /** @param  list<string>  $sections  names; none = one section "A" */
    public static function create(int $shopId, string $name, array $sections = []): SchoolClass
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['className' => 'Enter the class name.']);
        }

        if (SchoolClass::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['className' => 'There is already a class called '.$name.'.']);
        }

        return DB::transaction(function () use ($shopId, $name, $sections) {
            $class = new SchoolClass([
                'name' => mb_substr($name, 0, 60),
                'sort_order' => (int) SchoolClass::withoutGlobalScopes()->where('shop_id', $shopId)->max('sort_order') + 1,
            ]);
            $class->shop_id = $shopId;
            $class->save();

            $names = collect($sections)->map(fn ($s) => trim((string) $s))->filter()->unique()->values()->all() ?: ['A'];

            foreach ($names as $section) {
                self::addSection($class, $section);
            }

            return $class;
        });
    }

    public static function rename(SchoolClass $class, string $name): void
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['className' => 'Enter the class name.']);
        }

        if (SchoolClass::withoutGlobalScopes()->where('shop_id', $class->shop_id)->where('name', $name)->whereKeyNot($class->id)->exists()) {
            throw ValidationException::withMessages(['className' => 'There is already a class called '.$name.'.']);
        }

        $class->update(['name' => mb_substr($name, 0, 60)]);
    }

    /**
     * Annual or semesters, for a college with semesters. A class going to
     * semesters stops getting monthly fees from its next voucher; one with
     * courses registered can't go back, as its students' records are semesters.
     */
    public static function setMode(SchoolClass $class, AcademicMode $mode): void
    {
        if ($mode === AcademicMode::Semester && ! Shop::findOrFail($class->shop_id)->usesTool(EducationTool::Semesters)) {
            throw ValidationException::withMessages(['academicMode' => 'Only a college with semesters can run a class in semesters.']);
        }

        if ($mode === AcademicMode::Annual && $class->inSemesters()) {
            $registered = CourseRegistration::withoutGlobalScopes()
                ->whereIn('student_id', Student::withoutGlobalScopes()->whereIn('class_section_id', $class->sections()->pluck('id'))->select('id'))
                ->exists();

            if ($registered) {
                throw ValidationException::withMessages(['academicMode' => $class->name.' has courses registered, so it stays in semesters.']);
            }
        }

        $class->forceFill(['academic_mode' => $mode])->save();
    }

    public static function addSection(SchoolClass $class, string $name): ClassSection
    {
        $name = mb_substr(trim($name), 0, 40);

        if ($name === '') {
            throw ValidationException::withMessages(['sectionName' => 'Enter the section name.']);
        }

        if (ClassSection::withoutGlobalScopes()->where('school_class_id', $class->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['sectionName' => $class->name.' already has a section '.$name.'.']);
        }

        $section = new ClassSection(['school_class_id' => $class->id, 'name' => $name]);
        $section->shop_id = $class->shop_id;
        $section->save();

        return $section;
    }

    /** A section with no students (studying or left) can be removed; otherwise move them first. */
    public static function removeSection(ClassSection $section): void
    {
        if (Student::withoutGlobalScopes()->where('class_section_id', $section->id)->exists()) {
            throw ValidationException::withMessages(['section' => 'Students are in '.$section->label().'. Move them to another section first.']);
        }

        if (ClassSection::withoutGlobalScopes()->where('school_class_id', $section->school_class_id)->count() <= 1) {
            throw ValidationException::withMessages(['section' => 'A class keeps at least one section.']);
        }

        $section->delete();
    }

    /** A class with no students in any of its sections can be removed. */
    public static function remove(SchoolClass $class): void
    {
        if (Student::withoutGlobalScopes()->whereIn('class_section_id', ClassSection::withoutGlobalScopes()->where('school_class_id', $class->id)->select('id'))->exists()) {
            throw ValidationException::withMessages(['class' => 'Students are in '.$class->name.'. Move them first.']);
        }

        $class->delete();
    }

    /**
     * Who teaches a section: a teacher whose role is "only their own classes"
     * sees just these (App\Support\ClassScope).
     *
     * @param  list<int>  $employeeIds
     */
    public static function setTeachers(ClassSection $section, array $employeeIds): void
    {
        $valid = Employee::withoutGlobalScopes()->where('shop_id', $section->shop_id)->whereIn('id', array_map('intval', $employeeIds))->pluck('id')->all();
        $section->teachers()->sync($valid);
    }

    /** @return int students studying in the section */
    public static function headcount(ClassSection $section): int
    {
        return Student::withoutGlobalScopes()->where('class_section_id', $section->id)->where('status', StudentStatus::Active->value)->count();
    }
}
