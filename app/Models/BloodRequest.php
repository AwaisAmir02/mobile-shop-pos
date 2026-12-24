<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\BloodComponent;
use App\Enums\BloodGroup;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodRequestUrgency;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A doctor's request for blood for a patient: the component, how many units
 * and how soon, the patient's grouping, and the cross-matches and issues
 * against it. Why it was asked for (indication) is encrypted.
 */
class BloodRequest extends Model implements Auditable
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'request_no', 'patient_id', 'admission_id', 'emergency_arrival_id', 'component', 'units', 'urgency', 'indication', 'employee_id',
        'patient_group', 'grouped_by', 'grouped_at', 'status', 'requested_at', 'user_id'];

    protected $attributes = ['status' => 'open'];

    protected $hidden = ['indication'];

    protected function casts(): array
    {
        return [
            'component' => BloodComponent::class,
            'units' => 'integer',
            'urgency' => BloodRequestUrgency::class,
            'indication' => 'encrypted',
            'patient_group' => BloodGroup::class,
            'grouped_at' => 'datetime',
            'status' => BloodRequestStatus::class,
            'requested_at' => 'datetime',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::BloodRequest;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function crossmatches(): HasMany
    {
        return $this->hasMany(BloodCrossmatch::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(BloodIssue::class);
    }

    public function isOpen(): bool
    {
        return $this->status === BloodRequestStatus::Open;
    }
}
