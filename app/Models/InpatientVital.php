<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\RespiratorySupport;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\StrikesOut;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One set of vitals taken during a stay. A ward takes the basics every few
 * hours; an ICU charts hourly and adds consciousness (GCS), breathing
 * support and the fluid in and out. Readings are plain, to chart; the note
 * is encrypted.
 */
class InpatientVital extends Model implements Auditable
{
    use BelongsToShop, StrikesOut;

    protected $fillable = ['shop_id', 'admission_id', 'patient_id', 'taken_at', 'bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'resp_rate', 'spo2', 'sugar', 'pain',
        'gcs', 'respiratory_support', 'fio2', 'peep', 'cvp', 'intake_ml', 'output_ml', 'note', 'user_id'];

    protected $hidden = ['note'];

    protected function casts(): array
    {
        return [
            'taken_at' => 'datetime',
            'voided_at' => 'datetime',
            'temperature' => 'decimal:1',
            'sugar' => 'decimal:1',
            'respiratory_support' => RespiratorySupport::class,
            'note' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::InpatientVital;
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

    /** The readings, in the order a chart shows them. */
    public const READINGS = ['bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'resp_rate', 'spo2', 'sugar', 'pain',
        'gcs', 'respiratory_support', 'fio2', 'peep', 'cvp', 'intake_ml', 'output_ml'];

    /** The ICU's extra readings. */
    public const ICU_READINGS = ['gcs', 'respiratory_support', 'fio2', 'peep', 'cvp', 'intake_ml', 'output_ml'];

    /** One reading as written on the chart: "98.6", "40", or "" when not taken. */
    public function reading(string $key): string
    {
        $value = $this->getAttribute($key);

        if ($value === null) {
            return '';
        }

        $text = (string) $value;

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /** "120/80", or null. */
    public function bloodPressure(): ?string
    {
        return $this->bp_systolic && $this->bp_diastolic ? $this->bp_systolic.'/'.$this->bp_diastolic : null;
    }

    /** Mean arterial pressure, worked out from the blood pressure. */
    public function meanArterialPressure(): ?int
    {
        return $this->bp_systolic && $this->bp_diastolic ? (int) round(($this->bp_systolic + 2 * $this->bp_diastolic) / 3) : null;
    }
}
