<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A death in the hospital, on the death register: in a ward (the admission)
 * or in the emergency room, with the certifying doctor, the cause and its
 * ICD-10 code, the next of kin and to whom the body was handed. The cause
 * and the kin's CNIC are encrypted; the code is plain, to count by.
 */
class DeathRecord extends Model implements Auditable
{
    use BelongsToShop, GuardsSignedRecord;

    /** The register's own fields: corrected by an amendment once saved (App\Actions\ClinicalRecords). */
    public const LOCKED_FIELDS = ['died_at', 'cause', 'icd_code', 'icd_label', 'employee_id', 'next_of_kin', 'kin_relation', 'kin_phone', 'kin_cnic', 'body_handed_to', 'body_handed_at'];

    protected $fillable = ['shop_id', 'patient_id', 'admission_id', 'emergency_arrival_id', 'died_at', 'cause', 'icd_code', 'icd_label', 'employee_id', 'next_of_kin', 'kin_relation',
        'kin_phone', 'kin_cnic', 'body_handed_to', 'body_handed_at', 'user_id'];

    protected $hidden = ['cause', 'kin_cnic'];

    protected function casts(): array
    {
        return [
            'died_at' => 'datetime',
            'body_handed_at' => 'datetime',
            'cause' => 'encrypted',
            'kin_cnic' => 'encrypted',
        ];
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return self::LOCKED_FIELDS;
    }

    /** A register line is locked from the moment it is written. */
    public function wasLocked(): bool
    {
        return $this->exists && $this->getOriginal('id') !== null;
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::DeathRecord;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function arrival(): BelongsTo
    {
        return $this->belongsTo(EmergencyArrival::class, 'emergency_arrival_id')->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }
}
