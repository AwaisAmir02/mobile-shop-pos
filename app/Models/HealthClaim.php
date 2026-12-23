<?php

namespace App\Models;

use App\Enums\ClaimDocument;
use App\Enums\ClaimStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A claim on a panel or insurer for a visit or an admission: tracked and
 * flagged only. No insurer or TPA in Pakistan offers a claims API, so the
 * claim itself is filed outside the app; money the payer sends is received
 * on the payer account like any payment.
 */
class HealthClaim extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'health_payer_id', 'patient_id', 'visit_id', 'admission_id', 'member_no', 'amount_claimed', 'amount_approved', 'amount_paid',
        'status', 'submitted_on', 'decided_on', 'paid_on', 'documents', 'notes', 'user_id'];

    protected $attributes = ['status' => 'draft', 'amount_claimed' => 0];

    protected function casts(): array
    {
        return [
            'status' => ClaimStatus::class,
            'amount_claimed' => 'decimal:2',
            'amount_approved' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'submitted_on' => 'date',
            'decided_on' => 'date',
            'paid_on' => 'date',
            'documents' => 'array',
        ];
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(HealthPayer::class, 'health_payer_id')->withoutGlobalScopes();
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    /** @return list<ClaimDocument> the papers not ticked as ready */
    public function missingDocuments(): array
    {
        $ready = $this->documents ?? [];

        return array_values(array_filter(ClaimDocument::cases(), fn (ClaimDocument $doc) => ! in_array($doc->value, $ready, true)));
    }

    /** "CLM-000012". */
    public function number(): string
    {
        return 'CLM-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
