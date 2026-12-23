<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AdmissionStatus;
use App\Enums\AuditSubject;
use App\Enums\DischargeType;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A hospital admission (IPD): the bed stays, the advance (a deposit on the
 * payer account), the bills posted during the stay (sales.admission_id) and
 * the discharge summary, whose free text is encrypted and which can only be
 * amended once signed (App\Actions\Admissions).
 */
class Admission extends Model implements Auditable
{
    use BelongsToShop, BelongsToBranch, GuardsSignedRecord;

    /** The discharge summary's fields: written before signing, amended after. */
    public const SUMMARY_FIELDS = ['final_diagnosis', 'course', 'procedures_done', 'discharge_medication', 'discharge_advice', 'follow_up_on'];

    protected $fillable = ['shop_id', 'branch_id', 'patient_id', 'customer_id', 'employee_id', 'department_id', 'admitted_at', 'reason', 'icd_code', 'icd_label',
        'final_diagnosis', 'course', 'procedures_done', 'discharge_medication', 'discharge_advice', 'follow_up_on', 'is_private', 'user_id'];

    protected $attributes = ['status' => 'admitted', 'is_private' => false];

    protected $hidden = ['reason', 'final_diagnosis', 'course', 'procedures_done', 'discharge_medication', 'discharge_advice'];

    protected function casts(): array
    {
        return [
            'status' => AdmissionStatus::class,
            'discharge_type' => DischargeType::class,
            'admitted_at' => 'datetime',
            'discharged_at' => 'datetime',
            'summary_signed_at' => 'datetime',
            'follow_up_on' => 'date',
            'is_private' => 'boolean',
            'reason' => 'encrypted',
            'final_diagnosis' => 'encrypted',
            'course' => 'encrypted',
            'procedures_done' => 'encrypted',
            'discharge_medication' => 'encrypted',
            'discharge_advice' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::Admission;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withoutGlobalScopes();
    }

    public function stays(): HasMany
    {
        return $this->hasMany(BedStay::class)->withoutGlobalScopes()->orderBy('from_at')->orderBy('id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', AdmissionStatus::Admitted->value);
    }

    public function isOpen(): bool
    {
        return $this->status === AdmissionStatus::Admitted;
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return self::SUMMARY_FIELDS;
    }

    /** The discharge summary was signed before this save. */
    public function wasLocked(): bool
    {
        return $this->getOriginal('summary_signed_at') !== null;
    }

    public function summarySigned(): bool
    {
        return $this->summary_signed_at !== null;
    }
}
