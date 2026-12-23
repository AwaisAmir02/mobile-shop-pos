<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\ClinicalStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A prescription a doctor writes at a visit (not the pharmacy's register of
 * prescriptions received, SalePrescription). Printed on the clinic's
 * letterhead with the doctor's registration number; once signed it can't be
 * changed, only amended; the dispensary gives it out (dispense_sale_id).
 */
class PatientPrescription extends Model implements Auditable
{
    use BelongsToShop, GuardsSignedRecord;

    protected $fillable = ['shop_id', 'visit_id', 'patient_id', 'employee_id', 'notes'];

    protected $attributes = ['status' => 'open'];

    protected $hidden = ['notes'];

    protected function casts(): array
    {
        return ['status' => ClinicalStatus::class, 'signed_at' => 'datetime', 'dispensed_at' => 'datetime', 'notes' => 'encrypted'];
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return ['notes'];
    }

    /** Signed before this save. */
    public function wasLocked(): bool
    {
        return $this->getOriginal('signed_at') !== null;
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::Prescription;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function items(): HasMany
    {
        return $this->hasMany(PatientPrescriptionItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function isSigned(): bool
    {
        return $this->status === ClinicalStatus::Signed;
    }

    /** "RX-000045". */
    public function number(): string
    {
        return 'RX-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
