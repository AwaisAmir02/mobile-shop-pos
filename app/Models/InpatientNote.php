<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\InpatientNoteKind;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\StrikesOut;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated note on an admission's chart: the doctor's progress note or ward
 * round, or a nursing note. Encrypted; written once, struck out if wrong.
 */
class InpatientNote extends Model implements Auditable
{
    use BelongsToShop, StrikesOut;

    protected $fillable = ['shop_id', 'admission_id', 'patient_id', 'kind', 'written_at', 'body', 'employee_id', 'user_id'];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return [
            'kind' => InpatientNoteKind::class,
            'written_at' => 'datetime',
            'voided_at' => 'datetime',
            'body' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::InpatientNote;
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

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }
}
