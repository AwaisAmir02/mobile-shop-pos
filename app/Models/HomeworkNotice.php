<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A child's diary day sent to the family: one per student, section and day, so it never goes twice. */
class HomeworkNotice extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'student_id', 'class_section_id', 'set_on', 'notified_at'];

    protected function casts(): array
    {
        return ['set_on' => 'date', 'notified_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(ClassSection::class, 'class_section_id');
    }
}
