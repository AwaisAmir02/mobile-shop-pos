<?php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\AuditSubject;
use App\Enums\Gender;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A patient at a clinic or hospital. Their bills go on a payer account
 * (customer_id: themselves, a parent, a son), so dues, receipts and payments
 * work as for any customer. A patient is never a Customer, so nothing that
 * reaches customers (broadcasts, marketing, ads) can reach a patient.
 *
 * Their own phone is kept apart from the payer's: an adult's one-time codes
 * go only to it, so a family member paying the bills can't open their
 * records (App\Support\PatientAccess). The CNIC, allergies and conditions
 * are encrypted, and every view and change is logged (App\Support\AuditTrail).
 */
class Patient extends Model implements Auditable
{
    use BelongsToShop;

    public const ADULT_AGE = 18;

    /** The patient pays their own bills: the payer account is theirs. */
    public const SELF = 'Self';

    /** @var list<string> who the payer is to the patient */
    public const RELATIONS = [self::SELF, 'Father', 'Mother', 'Husband', 'Wife', 'Son', 'Daughter', 'Brother', 'Sister', 'Guardian', 'Employer', 'Other'];

    protected $fillable = ['shop_id', 'customer_id', 'name', 'relation', 'gender', 'date_of_birth', 'dob_estimated', 'phone', 'cnic', 'allergies', 'conditions'];

    protected $attributes = ['dob_estimated' => false];

    // Never serialised (a Livewire snapshot): shown only where a screen asks for them by name.
    protected $hidden = ['cnic', 'cnic_hash', 'allergies', 'conditions', 'photo_path'];

    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'date_of_birth' => 'date',
            'dob_estimated' => 'boolean',
            'cnic' => 'encrypted',
            'allergies' => 'encrypted',
            'conditions' => 'encrypted',
        ];
    }

    public function auditSubject(): AuditSubject
    {
        return AuditSubject::Patient;
    }

    public function auditAbout(): ?Model
    {
        return $this;
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withoutGlobalScopes();
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class)->orderByDesc('visited_at')->orderByDesc('id');
    }

    public function age(): ?int
    {
        return $this->date_of_birth?->age;
    }

    /** Under 18: their codes go to the payer (the guardian), not to them. */
    public function isMinor(): bool
    {
        return $this->age() !== null && $this->age() < self::ADULT_AGE;
    }

    /** "34 y, Female", or what is known of it. */
    public function ageSexLabel(): string
    {
        $age = $this->age();

        return implode(', ', array_filter([$age === null ? null : ($this->dob_estimated ? '~' : '').$age.' y', $this->gender?->personLabel()]));
    }

    /** The CNIC as a keyed hash of its digits, to find a patient by it without decrypting every row. */
    public static function cnicHash(?string $cnic): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $cnic);

        return $digits === '' ? null : hash_hmac('sha256', $digits, (string) config('app.key'));
    }

    /** "35202-1234567-1" from the digits. */
    public static function formatCnic(?string $cnic): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $cnic);

        return strlen($digits) === 13 ? substr($digits, 0, 5).'-'.substr($digits, 5, 7).'-'.substr($digits, 12) : ($digits === '' ? null : $digits);
    }
}
