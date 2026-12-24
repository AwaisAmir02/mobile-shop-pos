<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\MedicineFrequency;
use App\Enums\MedicineRoute;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A doctor's medicine order during an admission (the inpatient drug chart):
 * what, how much, by which route, how often and at what times, from when to
 * when. An order is never edited: to change it, the doctor stops it and
 * writes a new one, so the record shows what was ordered at every moment.
 * Its doses are recorded against it (MedicationDose).
 */
class MedicationOrder extends Model implements Auditable
{
    use BelongsToShop;

    public const STOP_FIELDS = ['stopped_at', 'stopped_by', 'stop_reason', 'updated_at'];

    protected $fillable = ['shop_id', 'admission_id', 'patient_id', 'product_id', 'medicine', 'dose', 'route', 'frequency', 'times', 'starts_at', 'ends_at',
        'instructions', 'employee_id', 'user_id'];

    protected $hidden = ['instructions'];

    protected function casts(): array
    {
        return [
            'route' => MedicineRoute::class,
            'frequency' => MedicineFrequency::class,
            'times' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'stopped_at' => 'datetime',
            'instructions' => 'encrypted',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $order) {
            if (array_diff(array_keys($order->getDirty()), self::STOP_FIELDS) !== [] || $order->getOriginal('stopped_at') !== null) {
                throw new LogicException('A medicine order is never edited: stop it and write a new one.');
            }
        });

        static::deleting(fn () => throw new LogicException('A medicine order is never deleted: stop it.'));
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::MedicationOrder;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function supplies(): HasMany
    {
        return $this->hasMany(MedicationSupply::class);
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function doses(): HasMany
    {
        return $this->hasMany(MedicationDose::class)->withoutGlobalScopes()->orderBy('recorded_at')->orderBy('id');
    }

    /** Orders not stopped. A course past its end date still counts until it is stopped or the patient leaves. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('stopped_at');
    }

    public function isStopped(): bool
    {
        return $this->stopped_at !== null;
    }

    /** When it stops giving doses: stopped, or its course's end, whichever is first. */
    public function endsBy(): ?CarbonInterface
    {
        return collect([$this->stopped_at, $this->ends_at])->filter()->sort()->first();
    }

    /** Given only when needed (SOS): no times of its own. */
    public function isWhenNeeded(): bool
    {
        return $this->frequency === MedicineFrequency::WhenNeeded;
    }

    /** "Paracetamol 1 g · IV · TDS". */
    public function summary(): string
    {
        return implode(' · ', array_filter([trim($this->medicine.' '.$this->dose), $this->route?->label(), $this->frequency?->label()]));
    }
}
