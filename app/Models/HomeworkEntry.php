<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a section's homework diary for a day (App\Actions\Homework):
 * the subject, what the children are to do, by when, and a note for parents.
 * Parents see the day's lines on their link once the diary is sent.
 */
class HomeworkEntry extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'class_section_id', 'subject_id', 'set_on', 'due_on', 'work', 'note', 'user_id', 'notified_at'];

    protected function casts(): array
    {
        return ['set_on' => 'date', 'due_on' => 'date', 'notified_at' => 'datetime'];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(ClassSection::class, 'class_section_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subjectLabel(): string
    {
        return $this->subject?->name ?? 'General';
    }
}
