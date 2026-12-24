<?php

namespace App\Models;

use App\Enums\SemesterStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A college semester (Fall 2026), shared by every class taught in semesters.
 * Students register their courses in it, marks are entered while it is Open,
 * and publishing freezes the grades into GPA, CGPA and the transcript
 * (App\Actions\Semesters). Its fees go on a voucher of their own
 * (App\Actions\SemesterFees).
 */
class Semester extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'starts_on', 'ends_on', 'status', 'published_at', 'published_by'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'status' => SemesterStatus::class, 'published_at' => 'datetime'];
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(CourseRegistration::class);
    }

    public function isPublished(): bool
    {
        return $this->status === SemesterStatus::Published;
    }

    /** "1 Sep 2026 – 31 Jan 2027". */
    public function datesLabel(): string
    {
        return $this->starts_on->format('j M Y').' – '.$this->ends_on->format('j M Y');
    }
}
