<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\ArrivalMode;
use App\Enums\AuditSubject;
use App\Enums\EmergencyOutcome;
use App\Enums\TriagePriority;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One arrival in the emergency room: when and how they came, the triage
 * colour, the ER doctor, and what happened next (sent home, admitted,
 * referred, left, died). Its own register rather than an OPD visit: an ER
 * patient isn't booked or tokened, and the register is what the hospital
 * reports from. The complaint is encrypted.
 */
class EmergencyArrival extends Model implements Auditable
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'branch_id', 'patient_id', 'arrived_at', 'arrival_mode', 'brought_by', 'triage', 'triaged_at', 'complaint', 'employee_id',
        'visit_id', 'seen_at', 'outcome', 'outcome_at', 'admission_id', 'referred_to', 'user_id'];

    protected $attributes = ['outcome' => 'waiting'];

    protected $hidden = ['complaint'];

    protected function casts(): array
    {
        return [
            'arrived_at' => 'datetime',
            'triaged_at' => 'datetime',
            'seen_at' => 'datetime',
            'outcome_at' => 'datetime',
            'arrival_mode' => ArrivalMode::class,
            'triage' => TriagePriority::class,
            'outcome' => EmergencyOutcome::class,
            'complaint' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::EmergencyArrival;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class)->withoutGlobalScopes();
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }

    public function medicoLegalCase(): HasOne
    {
        return $this->hasOne(MedicoLegalCase::class)->withoutGlobalScopes();
    }

    public function scopeWaiting(Builder $query): Builder
    {
        return $query->where('outcome', EmergencyOutcome::Waiting->value);
    }

    public function isWaiting(): bool
    {
        return $this->outcome === EmergencyOutcome::Waiting;
    }

    /** Waiting past their triage colour's longest wait without a doctor. */
    public function isOverdue(): bool
    {
        return $this->isWaiting() && $this->seen_at === null && $this->triage !== null
            && $this->arrived_at->copy()->addMinutes($this->triage->targetMinutes())->isPast();
    }
}
