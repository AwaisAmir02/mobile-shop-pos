<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One cell of a section's week: on this weekday, in this period, this subject with this teacher. */
class TimetableSlot extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'class_section_id', 'weekday', 'timetable_period_id', 'subject_id', 'employee_id'];

    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(TimetablePeriod::class, 'timetable_period_id');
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
