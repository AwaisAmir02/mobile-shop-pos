<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A unit signed out of the bank to a patient: who gave it out, who carried
 * it, when the transfusion ran, and whether it came back unused.
 */
class BloodIssue extends Model implements Auditable
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'blood_request_id', 'blood_unit_id', 'patient_id', 'issued_at', 'user_id', 'received_by', 'released_by_employee_id', 'sale_id',
        'transfusion_started_at', 'transfusion_ended_at', 'returned_at', 'return_reason', 'returned_by'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'transfusion_started_at' => 'datetime',
            'transfusion_ended_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::BloodIssue;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BloodUnit::class, 'blood_unit_id')->withoutGlobalScopes();
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(BloodRequest::class, 'blood_request_id')->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'released_by_employee_id')->withoutGlobalScopes();
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(TransfusionReaction::class);
    }

    public function isReturned(): bool
    {
        return $this->returned_at !== null;
    }
}
