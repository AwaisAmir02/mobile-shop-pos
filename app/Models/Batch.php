<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An academy batch (MDCAT Physics evening, O-Level Maths): one subject, one
 * teacher, a monthly fee billed on the family's voucher for each student in
 * it, and the teacher's share of what is collected for it (FeeShares). A
 * student may be in several.
 */
class Batch extends Model
{
    use BelongsToShop;

    public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    protected $fillable = ['shop_id', 'name', 'subject_id', 'employee_id', 'monthly_fee', 'share_percent', 'days', 'starts_at', 'ends_at', 'is_active'];

    protected $attributes = ['monthly_fee' => 0, 'share_percent' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return ['monthly_fee' => 'decimal:2', 'share_percent' => 'decimal:2', 'days' => 'array', 'is_active' => 'boolean'];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /** Students in it now (not left). */
    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class, 'batch_students')->withPivot(['joined_on', 'left_on'])->wherePivotNull('left_on')->orderBy('name');
    }

    /** "Mon, Wed, Fri 4:00 pm–5:30 pm", or "" without a schedule. */
    public function scheduleLabel(): string
    {
        $days = collect($this->days ?? [])->map(fn ($d) => self::DAYS[(int) $d] ?? null)->filter()->implode(', ');
        $time = $this->starts_at && $this->ends_at
            ? Carbon::parse($this->starts_at)->format('g:i a').'–'.Carbon::parse($this->ends_at)->format('g:i a')
            : '';

        return trim($days.' '.$time);
    }
}
