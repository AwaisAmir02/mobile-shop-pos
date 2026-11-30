<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One paper of an exam: a subject for a whole class (all its sections), or a batch's test. */
class ExamPaper extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'exam_id', 'school_class_id', 'batch_id', 'subject_id', 'max_marks', 'pass_marks'];

    protected function casts(): array
    {
        return ['max_marks' => 'decimal:2', 'pass_marks' => 'decimal:2'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function marks(): HasMany
    {
        return $this->hasMany(ExamMark::class);
    }

    /** "Maths · Class 5", "Physics · MDCAT evening". */
    public function label(): string
    {
        $group = $this->batch_id !== null ? ($this->batch?->name ?? 'Batch') : ($this->schoolClass?->name ?? 'Class');

        return ($this->subject?->name ?? 'Paper').' · '.$group;
    }
}
