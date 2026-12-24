<?php

namespace App\Enums;

/**
 * How a class is taught and graded. Annual is every school class and FA/FSc
 * today: fixed subjects, exams, percentage grades, monthly fee vouchers. A
 * college may run a class in semesters instead (a BS programme): each student
 * registers their own courses per semester, gets grade points, a GPA and a
 * CGPA, and is billed per semester (App\Actions\Semesters).
 */
enum AcademicMode: string
{
    case Annual = 'annual';
    case Semester = 'semester';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Annual (board exams)',
            self::Semester => 'Semesters & GPA',
        };
    }
}
