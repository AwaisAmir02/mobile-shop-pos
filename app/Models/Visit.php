<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\ClinicalStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One OPD visit: the consultation record (complaint, vitals, examination,
 * diagnosis with its ICD-10 code, advice, follow-up), its prescriptions and
 * tests, and the bill (sale_id). The free text is encrypted; the code and the
 * vitals are plain, to be searched and charted. Once signed, a change is an
 * amendment beside the original (App\Actions\ClinicalRecords).
 */
class Visit extends Model implements Auditable
{
    use BelongsToShop, BelongsToBranch, GuardsSignedRecord;

    /** The clinical fields a signed visit keeps, and amendments may change. */
    public const CLINICAL_FIELDS = ['complaint', 'examination', 'diagnosis', 'icd_code', 'advice', 'follow_up_on',
        'bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'weight', 'sugar'];

    protected $fillable = ['shop_id', 'branch_id', 'patient_id', 'employee_id', 'department_id', 'appointment_id', 'visited_at', 'complaint', 'bp_systolic', 'bp_diastolic',
        'pulse', 'temperature', 'weight', 'sugar', 'examination', 'diagnosis', 'icd_code', 'icd_label', 'advice', 'follow_up_on', 'is_private', 'user_id'];

    protected $attributes = ['status' => 'open', 'is_private' => false];

    protected $hidden = ['complaint', 'examination', 'diagnosis', 'advice'];

    protected function casts(): array
    {
        return [
            'visited_at' => 'datetime',
            'follow_up_on' => 'date',
            'signed_at' => 'datetime',
            'status' => ClinicalStatus::class,
            'is_private' => 'boolean',
            'complaint' => 'encrypted',
            'examination' => 'encrypted',
            'diagnosis' => 'encrypted',
            'advice' => 'encrypted',
            'temperature' => 'decimal:1',
            'weight' => 'decimal:1',
            'sugar' => 'decimal:1',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::Visit;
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

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(PatientPrescription::class)->orderBy('id');
    }

    public function labOrders(): HasMany
    {
        return $this->hasMany(LabOrder::class)->orderBy('id');
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return self::CLINICAL_FIELDS;
    }

    /** Signed before this save. */
    public function wasLocked(): bool
    {
        return $this->getOriginal('signed_at') !== null;
    }

    public function isSigned(): bool
    {
        return $this->status === ClinicalStatus::Signed;
    }

    /** "OPD-000123". */
    public function number(): string
    {
        return 'OPD-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** "120/80", or null. */
    public function bloodPressure(): ?string
    {
        return $this->bp_systolic && $this->bp_diastolic ? $this->bp_systolic.'/'.$this->bp_diastolic : null;
    }
}
