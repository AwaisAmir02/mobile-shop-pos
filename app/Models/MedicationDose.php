<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\DoseStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\StrikesOut;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the medication administration record (MAR): a dose of an
 * order given, held, refused or missed, when, and by whom. Due_at is the
 * scheduled time it answers (null for a when-needed dose). The note says
 * why one wasn't given; it's encrypted.
 */
class MedicationDose extends Model implements Auditable
{
    use BelongsToShop, StrikesOut;

    protected $fillable = ['shop_id', 'medication_order_id', 'admission_id', 'patient_id', 'due_at', 'recorded_at', 'status', 'note', 'user_id'];

    protected $hidden = ['note'];

    protected function casts(): array
    {
        return [
            'due_at' => 'datetime',
            'recorded_at' => 'datetime',
            'voided_at' => 'datetime',
            'status' => DoseStatus::class,
            'note' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::MedicationDose;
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(MedicationOrder::class, 'medication_order_id')->withoutGlobalScopes();
    }
}
