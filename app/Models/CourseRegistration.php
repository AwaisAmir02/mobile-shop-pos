<?php

namespace App\Models;

use App\Enums\CourseStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One course a student takes in one semester: its credit hours as they were
 * when registered, whether it repeats an earlier attempt, the marks out of 100,
 * and the grade and grade points they give (App\Support\GradePoints). A
 * withdrawn course shows as W; one with no marks when results are published
 * shows as I (incomplete). Neither counts in GPA.
 */
class CourseRegistration extends Model
{
    use BelongsToShop;

    public const WITHDRAWN = 'W';

    public const INCOMPLETE = 'I';

    protected $fillable = ['shop_id', 'semester_id', 'student_id', 'subject_id', 'credit_hours', 'is_repeat', 'status', 'marks', 'grade', 'grade_points', 'user_id'];

    protected $attributes = ['status' => 'registered', 'is_repeat' => false];

    protected function casts(): array
    {
        return [
            'credit_hours' => 'decimal:1',
            'is_repeat' => 'boolean',
            'status' => CourseStatus::class,
            'marks' => 'decimal:2',
            'grade_points' => 'decimal:2',
        ];
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function isWithdrawn(): bool
    {
        return $this->status === CourseStatus::Withdrawn;
    }

    /** Graded with points: the only kind that counts in GPA. */
    public function counts(): bool
    {
        return ! $this->isWithdrawn() && $this->grade_points !== null && (float) $this->credit_hours > 0;
    }

    /** A, B+, F, W, I, or a dash before marks are in. */
    public function gradeLabel(): string
    {
        if ($this->isWithdrawn()) {
            return self::WITHDRAWN;
        }

        return $this->grade ?? '—';
    }
}
