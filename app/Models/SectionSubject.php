<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A subject taught in one section, and who teaches it: the one table the
 * timetable, marks entry (a teacher limited to their own classes enters only
 * their subjects) and the tuition fee share all ask.
 */
class SectionSubject extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'class_section_id', 'subject_id', 'employee_id', 'share_percent'];

    protected $attributes = ['share_percent' => 0];

    protected function casts(): array
    {
        return ['share_percent' => 'decimal:2'];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(ClassSection::class, 'class_section_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
