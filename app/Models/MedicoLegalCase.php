<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\MlcCaseType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A medico-legal case (MLC): an injury, poisoning or assault the police must
 * know about, on its own register with the police station, the officer and
 * the docket number. Raised from an emergency arrival or an admission. The
 * examining doctor's findings are encrypted.
 */
class MedicoLegalCase extends Model implements Auditable
{
    use BelongsToShop, GuardsSignedRecord;

    /** The register's own fields: corrected by an amendment once saved (App\Actions\ClinicalRecords). */
    public const LOCKED_FIELDS = ['case_type', 'incident_at', 'brought_by', 'police_station', 'police_informed_at', 'officer_name', 'officer_rank', 'officer_number',
        'docket_no', 'findings', 'employee_id'];

    protected $fillable = ['shop_id', 'patient_id', 'emergency_arrival_id', 'admission_id', 'case_type', 'reported_at', 'incident_at', 'brought_by', 'police_station',
        'police_informed_at', 'officer_name', 'officer_rank', 'officer_number', 'docket_no', 'findings', 'employee_id', 'user_id'];

    protected $hidden = ['findings'];

    protected function casts(): array
    {
        return [
            'case_type' => MlcCaseType::class,
            'reported_at' => 'datetime',
            'incident_at' => 'datetime',
            'police_informed_at' => 'datetime',
            'findings' => 'encrypted',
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
        return AuditSubject::MedicoLegalCase;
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
