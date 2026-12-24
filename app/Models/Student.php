<?php

namespace App\Models;

use App\Enums\Gender;
use App\Enums\StudentStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A child (or adult learner) at a school, college or academy. Their family is
 * a Customer (customer_id): the one who pays and whom the school messages, so
 * fees, dues, reminders and the parent link all work as they do for any
 * customer. A student is never a Customer, so nothing that reaches customers
 * (broadcasts, marketing) can reach a child.
 *
 * Kept to the minimum: no B-Form / CNIC, no medical notes. The photo is on
 * the private disk (Students::PHOTO_DISK); the home address (for transport
 * and, if the school chooses, the ID card) is encrypted and hidden, and no
 * parent-facing page shows it. A fingerprint never leaves the device: only
 * the guardian's consent is kept, and the student's PIN on the shop's one
 * range. Students::erase() clears the
 * personal details of one who left; the fee lines they were billed on stay,
 * as part of the school's accounts, and never carried their name.
 */
class Student extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'name', 'guardian_relation', 'gender', 'date_of_birth', 'admission_no', 'admitted_on', 'class_section_id', 'roll_no', 'home_address', 'transport_route_id', 'transport_stop', 'status', 'left_on', 'left_reason', 'photo_path', 'concession_percent', 'card_show_phone', 'card_show_address'];

    protected $attributes = ['status' => 'active', 'concession_percent' => 0];

    // Private: never serialised (a Livewire snapshot, an API answer). The address and the card token
    // are shown only where a screen asks for them by name.
    protected $hidden = ['photo_path', 'home_address', 'badge_token', 'attendance_pin'];

    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'status' => StudentStatus::class,
            'date_of_birth' => 'date',
            'admitted_on' => 'date',
            'left_on' => 'date',
            'concession_percent' => 'decimal:2',
            'erased_at' => 'datetime',
            // Encrypted at rest: a child's home address (transport pickup, the ID card if the school chooses).
            'home_address' => 'encrypted',
            'attendance_pin' => 'integer',
            'biometric_consent_at' => 'datetime',
            'card_show_phone' => 'boolean',
            'card_show_address' => 'boolean',
        ];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(ClassSection::class, 'class_section_id');
    }

    public function feeOverrides(): HasMany
    {
        return $this->hasMany(StudentFee::class);
    }

    public function transportRoute(): BelongsTo
    {
        return $this->belongsTo(TransportRoute::class);
    }

    /** Batches they are in now (Academy). */
    public function batches(): BelongsToMany
    {
        return $this->belongsToMany(Batch::class, 'batch_students')->withPivot(['joined_on', 'left_on'])->wherePivotNull('left_on')->orderBy('name');
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(StudentCertificate::class)->orderByDesc('issued_on')->orderByDesc('id');
    }

    /** Whether a guardian has consented to the child's fingerprint being enrolled on the device. */
    public function hasBiometricConsent(): bool
    {
        return $this->biometric_consent_at !== null;
    }

    /** Courses registered per semester (a class taught in semesters). */
    public function courseRegistrations(): HasMany
    {
        return $this->hasMany(CourseRegistration::class);
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class)->orderBy('from_date')->orderBy('id');
    }

    public function isActive(): bool
    {
        return $this->status === StudentStatus::Active;
    }

    public function classLabel(): string
    {
        return $this->section?->label() ?? '—';
    }
}
