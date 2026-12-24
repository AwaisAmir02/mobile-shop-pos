<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\BloodGroup;
use App\Enums\DonationKind;
use App\Enums\ScreeningResult;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One donation: the donor's checks before it, the bag's grouping, and its
 * infection screening. The markers are encrypted (tti_results); the overall
 * result (screening) is what releases or discards the units made from it.
 */
class BloodDonation extends Model implements Auditable
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'donation_no', 'blood_donor_id', 'kind', 'for_patient_id', 'collected_at', 'weight_kg', 'hb', 'bp_systolic', 'bp_diastolic',
        'pulse', 'volume_ml', 'donor_reaction', 'blood_group', 'grouped_by', 'grouped_at', 'screening', 'tti_results', 'screened_by', 'screened_at', 'user_id'];

    protected $attributes = ['screening' => 'pending'];

    protected $hidden = ['tti_results', 'donor_reaction'];

    protected function casts(): array
    {
        return [
            'kind' => DonationKind::class,
            'collected_at' => 'datetime',
            'weight_kg' => 'decimal:1',
            'hb' => 'decimal:1',
            'blood_group' => BloodGroup::class,
            'grouped_at' => 'datetime',
            'screening' => ScreeningResult::class,
            'tti_results' => 'encrypted:array',
            'screened_at' => 'datetime',
            'donor_reaction' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::BloodDonation;
    }

    public function auditAbout(): ?Model
    {
        return $this->donor;
    }

    public function donor(): BelongsTo
    {
        return $this->belongsTo(BloodDonor::class, 'blood_donor_id')->withoutGlobalScopes();
    }

    public function forPatient(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'for_patient_id')->withoutGlobalScopes();
    }

    public function units(): HasMany
    {
        return $this->hasMany(BloodUnit::class);
    }
}
