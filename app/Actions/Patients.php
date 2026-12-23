<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\Gender;
use App\Models\Customer;
use App\Models\Patient;
use App\Support\AuditTrail;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Patient registration (Hospitals & Clinics). Each patient gets the next MR
 * number and a payer account: an existing Customer, or one made here from the
 * payer's name and phone (an existing account with that phone is used, so a
 * family's patients share one account and one set of dues).
 *
 * The patient's own phone is kept apart from the payer's: it is where an
 * adult's one-time codes go (PatientAccess). The CNIC is encrypted and kept
 * with a keyed hash for lookups. Every registration and change is logged.
 *
 * Retention (docs/patient-data.md): nothing here deletes a patient. Medical
 * records are kept indefinitely and purged only on request, with legal
 * sign-off, by HisabOKitab, never from a shop screen.
 */
class Patients
{
    public const PHOTO_DISK = 'local';

    public const PHOTO_MAX_KB = 2048;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'relation' => ['nullable', Rule::in(Patient::RELATIONS)],
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20'],
            'cnic' => ['nullable', 'string', 'regex:/^\d{5}-?\d{7}-?\d$/'],
            'allergies' => ['nullable', 'string', 'max:500'],
            'conditions' => ['nullable', 'string', 'max:500'],
            'photo' => ['nullable', 'image', 'max:'.self::PHOTO_MAX_KB],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields  rules() keys
     * @param  array{customer_id?: ?int, name?: ?string, phone?: ?string}  $payer  an existing account, or a new one; none means the patient pays
     */
    public static function register(int $shopId, array $fields, array $payer = []): Patient
    {
        $data = validator($fields, self::rules(), self::messages())->validate();
        self::assertPhone($data['phone'] ?? null);

        return DB::transaction(function () use ($shopId, $data, $payer) {
            $self = empty($payer['customer_id']) && trim((string) ($payer['name'] ?? '')) === '';
            $account = $self
                ? self::accountFor($shopId, ['name' => $data['name'], 'phone' => $data['phone'] ?? null])
                : self::accountFor($shopId, $payer);

            $patient = new Patient(self::attributes($data) + ['customer_id' => $account->id, 'relation' => $self ? Patient::SELF : ($data['relation'] ?? null)]);
            $patient->shop_id = $shopId;
            $patient->mr_no = self::nextMrNo($shopId);
            $patient->cnic_hash = Patient::cnicHash($patient->cnic);
            $patient->save();

            self::storePhoto($patient, $data['photo'] ?? null);
            AuditTrail::record($patient, AccessAction::Created, 'Registered '.$patient->mr_no);

            return $patient;
        });
    }

    /** @param  array<string, mixed>  $fields  rules() keys (photo optional: none keeps the old one) */
    public static function update(Patient $patient, array $fields): Patient
    {
        $data = validator($fields, self::rules(), self::messages())->validate();
        self::assertPhone($data['phone'] ?? null);

        return DB::transaction(function () use ($patient, $data) {
            $patient->fill(self::attributes($data) + ['relation' => $data['relation'] ?? $patient->relation]);
            $patient->cnic_hash = Patient::cnicHash($patient->cnic);
            $changed = array_keys($patient->getDirty());
            $patient->save();
            self::storePhoto($patient, $data['photo'] ?? null);

            if ($changed !== [] || isset($data['photo'])) {
                AuditTrail::record($patient, AccessAction::Updated, 'Changed: '.implode(', ', array_map(fn (string $f) => str_replace('_', ' ', $f), $changed ?: ['photo'])));
            }

            return $patient;
        });
    }

    /** Moves the patient's future bills to another payer account; bills already made stay where they are. */
    public static function changePayer(Patient $patient, array $payer, ?string $relation): Patient
    {
        $account = self::accountFor($patient->shop_id, $payer);
        $patient->update(['customer_id' => $account->id, 'relation' => in_array($relation, Patient::RELATIONS, true) ? $relation : null]);
        AuditTrail::record($patient, AccessAction::Updated, 'Payer account changed to '.$account->name);

        return $patient;
    }

    /**
     * Patients whose MR number, name, own phone or payer phone matches, or with exactly this CNIC.
     *
     * @return Builder<Patient>
     */
    public static function search(int $shopId, string $term): Builder
    {
        $term = trim($term);
        $digits = preg_replace('/\D/', '', $term);
        $hash = strlen((string) $digits) === 13 ? Patient::cnicHash($digits) : null;
        $phone = PhoneNumber::normalize($term);

        return Patient::withoutGlobalScopes()->where('shop_id', $shopId)
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('mr_no', 'like', '%'.$term.'%')
                ->orWhere('name', 'like', '%'.$term.'%')
                ->when($phone !== null, fn ($q) => $q->orWhere('phone', $phone)
                    ->orWhereIn('customer_id', Customer::withoutGlobalScopes()->where('shop_id', $shopId)->where('phone_normalized', $phone)->select('id')))
                ->when($hash !== null, fn ($q) => $q->orWhere('cnic_hash', $hash))));
    }

    /** The next MR number for the shop: MR-000001, MR-000002… */
    public static function nextMrNo(int $shopId): string
    {
        $last = (int) Patient::withoutGlobalScopes()->where('shop_id', $shopId)->where('mr_no', 'like', 'MR-%')->lockForUpdate()
            ->max(DB::raw('CAST(SUBSTRING(mr_no, 4) AS UNSIGNED)'));

        return 'MR-'.str_pad((string) ($last + 1), 6, '0', STR_PAD_LEFT);
    }

    /** The chosen account, or one found or made from the name and phone. */
    public static function accountFor(int $shopId, array $payer): Customer
    {
        if (! empty($payer['customer_id'])) {
            return Customer::withoutGlobalScopes()->where('shop_id', $shopId)->findOrFail((int) $payer['customer_id']);
        }

        $name = trim((string) ($payer['name'] ?? ''));
        $phone = trim((string) ($payer['phone'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['payerName' => 'Enter who pays the bills, or leave it for the patient to pay their own.']);
        }

        $normalized = PhoneNumber::normalize($phone);

        if ($phone !== '' && $normalized === null) {
            throw ValidationException::withMessages(['payerPhone' => 'That isn\'t a valid mobile number.']);
        }

        $existing = $normalized === null ? null : Customer::withoutGlobalScopes()->where('shop_id', $shopId)->where('phone_normalized', $normalized)->orderBy('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        $customer = new Customer(['name' => mb_substr($name, 0, 100), 'phone' => $phone === '' ? null : $phone]);
        $customer->shop_id = $shopId;
        $customer->save();

        return $customer;
    }

    /** A date of birth from either the date or an age in years (estimated: 1 January of that year). */
    protected static function attributes(array $data): array
    {
        $dob = filled($data['date_of_birth'] ?? null) ? Carbon::parse($data['date_of_birth'])->toDateString() : null;
        $estimated = false;

        if ($dob === null && filled($data['age'] ?? null)) {
            $dob = now('Asia/Karachi')->subYears((int) $data['age'])->startOfYear()->toDateString();
            $estimated = true;
        }

        return [
            'name' => trim($data['name']),
            'gender' => $data['gender'] ?? null,
            'date_of_birth' => $dob,
            'dob_estimated' => $estimated,
            'phone' => filled($data['phone'] ?? null) ? PhoneNumber::normalize($data['phone']) : null,
            'cnic' => filled($data['cnic'] ?? null) ? Patient::formatCnic($data['cnic']) : null,
            'allergies' => filled($data['allergies'] ?? null) ? trim($data['allergies']) : null,
            'conditions' => filled($data['conditions'] ?? null) ? trim($data['conditions']) : null,
        ];
    }

    protected static function assertPhone(?string $phone): void
    {
        if (filled($phone) && PhoneNumber::normalize($phone) === null) {
            throw ValidationException::withMessages(['phone' => 'That isn\'t a valid mobile number.']);
        }
    }

    /** @return array<string, string> */
    protected static function messages(): array
    {
        return ['cnic.regex' => 'A CNIC has 13 digits, like 35202-1234567-1.'];
    }

    protected static function storePhoto(Patient $patient, mixed $photo): void
    {
        if (! $photo instanceof UploadedFile) {
            return;
        }

        $old = $patient->photo_path;
        $patient->forceFill(['photo_path' => $photo->store('patients/'.$patient->shop_id, self::PHOTO_DISK)])->save();

        if ($old !== null) {
            Storage::disk(self::PHOTO_DISK)->delete($old);
        }
    }
}
