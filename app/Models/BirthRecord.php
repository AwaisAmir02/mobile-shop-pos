<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\BirthOutcome;
use App\Enums\DeliveryMethod;
use App\Enums\Gender;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A baby born in the hospital, on the birth register: one line per baby
 * (twins are two), against the mother's admission. Its birth slip is what
 * the family takes to the union council or NADRA. The notes are encrypted.
 */
class BirthRecord extends Model implements Auditable
{
    use BelongsToShop, GuardsSignedRecord;

    /** The register's own fields: corrected by an amendment once saved (App\Actions\ClinicalRecords). */
    public const LOCKED_FIELDS = ['born_at', 'gender', 'weight_grams', 'delivery', 'outcome', 'father_name', 'employee_id', 'notes'];

    protected $fillable = ['shop_id', 'admission_id', 'mother_patient_id', 'born_at', 'gender', 'weight_grams', 'delivery', 'outcome', 'father_name', 'employee_id', 'notes', 'user_id'];

    protected $hidden = ['notes'];

    protected function casts(): array
    {
        return [
            'born_at' => 'datetime',
            'gender' => Gender::class,
            'delivery' => DeliveryMethod::class,
            'outcome' => BirthOutcome::class,
            'weight_grams' => 'integer',
            'notes' => 'encrypted',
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
        return AuditSubject::BirthRecord;
    }

    public function auditAbout(): ?Model
    {
        return $this->mother;
    }

    public function mother(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'mother_patient_id')->withoutGlobalScopes();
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
