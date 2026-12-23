<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A staff member who sees patients: their registration number (PMDC) is
 * printed on their prescriptions, their fee fills the consultation line and
 * their share is a commission rule on consultations (App\Actions\Doctors).
 */
class Doctor extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'employee_id', 'department_id', 'specialty', 'qualifications', 'registration_no', 'consultation_fee', 'share_percent', 'is_active'];

    protected $attributes = ['is_active' => true, 'consultation_fee' => 0];

    protected function casts(): array
    {
        return ['consultation_fee' => 'decimal:2', 'share_percent' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withoutGlobalScopes();
    }

    /** "Dr Ayesha Khan", unless their name already says so. */
    public function displayName(): string
    {
        $name = (string) $this->employee?->name;

        return preg_match('/^dr\.?\s/i', $name) ? $name : 'Dr '.$name;
    }
}
