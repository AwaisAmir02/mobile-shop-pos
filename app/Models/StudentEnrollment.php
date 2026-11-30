<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Which section a student was in, from when to when (admission, promotion, a move). Holds no personal details. */
class StudentEnrollment extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'student_id', 'class_section_id', 'from_date', 'to_date'];

    protected function casts(): array
    {
        return ['from_date' => 'date', 'to_date' => 'date'];
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(ClassSection::class, 'class_section_id');
    }
}
