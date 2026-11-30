<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's mark for one day, by the teacher of the section they were in
 * that day (App\Actions\ClassAttendance). alerted_at: the absence
 * alert went to the parent (sent once).
 */
class StudentAttendance extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'student_id', 'class_section_id', 'date', 'status', 'source', 'user_id', 'alerted_at'];

    protected function casts(): array
    {
        // source: null = the teacher's mark; device / qr = a punch or card scan (StudentCheckIns).
        return ['date' => 'date', 'status' => AttendanceStatus::class, 'source' => \App\Enums\CheckInSource::class, 'alerted_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }
}
