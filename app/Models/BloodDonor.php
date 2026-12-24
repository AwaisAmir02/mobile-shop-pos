<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Someone who gives blood at the hospital's bank. Their CNIC and the reason
 * for a deferral are encrypted; whether and until when they're deferred is
 * plain, so the bank can refuse a donation on it.
 */
class BloodDonor extends Model implements Auditable
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'donor_no', 'name', 'cnic', 'phone', 'gender', 'date_of_birth', 'blood_group', 'deferred_until', 'deferred_permanently',
        'deferral_reason', 'user_id'];

    protected $hidden = ['cnic', 'deferral_reason'];

    protected function casts(): array
    {
        return [
            'cnic' => 'encrypted',
            'gender' => Gender::class,
            'date_of_birth' => 'date',
            'blood_group' => BloodGroup::class,
            'deferred_until' => 'date',
            'deferred_permanently' => 'boolean',
            'deferral_reason' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::BloodDonor;
    }

    public function auditAbout(): ?Model
    {
        return $this;
    }

    public function donations(): HasMany
    {
        return $this->hasMany(BloodDonation::class);
    }

    public function isDeferredOn(CarbonInterface $day): bool
    {
        return $this->deferred_permanently || ($this->deferred_until !== null && $this->deferred_until->gte($day->copy()->startOfDay()));
    }

    public function age(): ?int
    {
        return $this->date_of_birth?->age;
    }
}
