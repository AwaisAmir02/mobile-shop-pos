<?php

namespace App\Models;

use App\Enums\MedicineFrequency;
use App\Enums\MedicineTiming;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One medicine on a prescription: from the dispensary's stock (product_id) or
 * typed in. Fixed once the prescription is signed: a change is a new
 * prescription, never an edit.
 */
class PatientPrescriptionItem extends Model
{
    use BelongsToShop, GuardsSignedRecord;

    public $timestamps = false;

    protected $fillable = ['shop_id', 'patient_prescription_id', 'product_id', 'medicine', 'dose', 'frequency', 'days', 'timing', 'instructions', 'quantity', 'sort_order'];

    protected function casts(): array
    {
        return ['frequency' => MedicineFrequency::class, 'timing' => MedicineTiming::class, 'days' => 'integer', 'quantity' => 'decimal:3'];
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return ['product_id', 'medicine', 'dose', 'frequency', 'days', 'timing', 'instructions', 'quantity'];
    }

    public function wasLocked(): bool
    {
        return PatientPrescription::withoutGlobalScopes()->whereKey($this->getOriginal('patient_prescription_id') ?? $this->patient_prescription_id)
            ->whereNotNull('signed_at')->exists();
    }

    public function prescription(): BelongsTo
    {
        return $this->belongsTo(PatientPrescription::class, 'patient_prescription_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    /** "1 tablet · BD · 5 days · After meals". */
    public function summary(): string
    {
        return implode(' · ', array_filter([$this->dose, $this->frequency?->label(), $this->days ? $this->days.' '.str('day')->plural($this->days) : null, $this->timing?->english()]));
    }
}
