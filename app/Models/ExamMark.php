<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student's marks on one paper; absent counts as 0 and fails the paper. */
class ExamMark extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'exam_paper_id', 'student_id', 'marks', 'absent', 'user_id'];

    protected $attributes = ['absent' => false];

    protected function casts(): array
    {
        return ['marks' => 'decimal:2', 'absent' => 'boolean'];
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExamPaper::class, 'exam_paper_id');
    }
}
