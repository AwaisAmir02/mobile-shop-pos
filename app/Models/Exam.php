<?php

namespace App\Models;

use App\Enums\ExamStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An exam or test (Mid-term 2026, Monthly test Nov): papers per class
 * subject or per batch, marks entered while Draft, results and report
 * cards once Published (App\Actions\Exams, App\ReportQueries\ExamResults).
 */
class Exam extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'held_on', 'status', 'published_at', 'published_by'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['held_on' => 'date', 'status' => ExamStatus::class, 'published_at' => 'datetime'];
    }

    public function papers(): HasMany
    {
        return $this->hasMany(ExamPaper::class)->orderBy('school_class_id')->orderBy('batch_id')->orderBy('id');
    }

    public function isPublished(): bool
    {
        return $this->status === ExamStatus::Published;
    }
}
