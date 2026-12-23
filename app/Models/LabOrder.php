<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\LabKind;
use App\Enums\LabOrderStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A lab or radiology test ordered for a patient, at a visit or during an
 * admission: its status, its parameter results (lab_order_results), a report
 * from an outside lab (attachment, private disk) and the bill it went on.
 * Signed once reported; a change after that is an amendment.
 */
class LabOrder extends Model implements Auditable
{
    use BelongsToShop, GuardsSignedRecord;

    protected $fillable = ['shop_id', 'patient_id', 'visit_id', 'admission_id', 'lab_test_id', 'test_name', 'kind', 'price', 'employee_id', 'outsourced_to', 'user_id'];

    protected $attributes = ['status' => 'ordered', 'kind' => 'lab', 'price' => 0];

    protected $hidden = ['result_note', 'attachment_path'];

    protected function casts(): array
    {
        return [
            'status' => LabOrderStatus::class,
            'kind' => LabKind::class,
            'price' => 'decimal:2',
            'signed_at' => 'datetime',
            'notified_at' => 'datetime',
            'result_note' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::LabOrder;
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

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }

    public function results(): HasMany
    {
        return $this->hasMany(LabOrderResult::class)->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return ['result_note', 'attachment_path'];
    }

    /** Reported (signed) before this save. */
    public function wasLocked(): bool
    {
        return $this->getOriginal('signed_at') !== null;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    /** Whether the patient's link may show it: reported, and not from a visit kept off the link. */
    public function isPrivate(): bool
    {
        return (bool) ($this->visit?->is_private || $this->admission?->is_private);
    }

    /** "LAB-000077". */
    public function number(): string
    {
        return 'LAB-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
