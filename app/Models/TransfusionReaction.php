<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\ReactionSeverity;
use App\Enums\TransfusionReactionKind;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A reaction to a transfusion, reported against the unit given: written once; what was seen and done are encrypted. */
class TransfusionReaction extends Model implements Auditable
{
    use AppendOnly, BelongsToShop;

    protected $fillable = ['shop_id', 'blood_issue_id', 'patient_id', 'noticed_at', 'kind', 'severity', 'details', 'action_taken', 'user_id'];

    protected $hidden = ['details', 'action_taken'];

    protected function casts(): array
    {
        return [
            'noticed_at' => 'datetime',
            'kind' => TransfusionReactionKind::class,
            'severity' => ReactionSeverity::class,
            'details' => 'encrypted',
            'action_taken' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::TransfusionReaction;
    }

    public function auditAbout(): ?Model
    {
        return $this->patient;
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(BloodIssue::class, 'blood_issue_id')->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
