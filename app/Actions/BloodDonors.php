<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\BloodComponent;
use App\Enums\BloodDiscardReason;
use App\Enums\BloodGroup;
use App\Enums\BloodUnitStatus;
use App\Enums\DonationKind;
use App\Enums\Gender;
use App\Enums\ScreeningResult;
use App\Enums\TtiMarker;
use App\Models\BloodDonation;
use App\Models\BloodDonor;
use App\Models\BloodUnit;
use App\Models\Patient;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The blood bank's donors and their donations. A donation is taken only from
 * an eligible donor (age, not deferred, long enough since the last one) who
 * passes the checks before it; its bags wait in quarantine until the bag is
 * grouped and screened for the transfusion-transmissible infections. Cleared,
 * they go on the shelf; a reactive marker discards every bag and defers the
 * donor for good, to be told and referred.
 */
class BloodDonors
{
    public const MIN_AGE = 18;
    public const MAX_AGE = 60;
    public const MIN_WEIGHT_KG = 50;
    public const MIN_HB = 12.5;
    public const SYSTOLIC = [100, 180];
    public const DIASTOLIC = [60, 100];
    public const PULSE = [60, 100];
    /** Days between whole-blood donations. */
    public const INTERVAL_DAYS = ['male' => 90, 'female' => 120];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'cnic' => ['nullable', 'string', 'regex:/^\d{5}-?\d{7}-?\d$/'],
            'phone' => ['nullable', 'string', 'max:20'],
            'gender' => ['required', Rule::enum(Gender::class)],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'blood_group' => ['nullable', Rule::enum(BloodGroup::class)],
        ];
    }

    /** @param  array<string, mixed>  $fields  rules() keys */
    public static function save(int $shopId, array $fields, User $user, ?BloodDonor $donor = null): BloodDonor
    {
        $data = validator($fields, self::rules(), ['cnic.regex' => 'A CNIC has 13 digits, like 35202-1234567-1.'])->validate();
        $data['cnic'] = filled($data['cnic'] ?? null) ? Patient::formatCnic($data['cnic']) : null;
        $data['blood_group'] = ($data['blood_group'] ?? null) ?: null;

        return DB::transaction(function () use ($shopId, $data, $user, $donor) {
            if ($donor === null) {
                $donor = new BloodDonor($data + ['user_id' => $user->id]);
                $donor->shop_id = $shopId;
                $donor->donor_no = RegisterNumbers::next(BloodDonor::class, 'donor_no', 'BD', $shopId);
                $donor->save();
                AuditTrail::record($donor, AccessAction::Created, $donor->donor_no, $user);

                return $donor;
            }

            $donor->fill($data)->save();
            AuditTrail::record($donor, AccessAction::Updated, null, $user);

            return $donor;
        });
    }

    /** Defers a donor until a date, or for good; the reason is encrypted. */
    public static function defer(BloodDonor $donor, ?string $until, bool $permanently, string $reason, User $user): BloodDonor
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['deferReason' => 'Say why the donor is deferred.']);
        }

        if (! $permanently && ($until === null || Carbon::parse($until)->isPast())) {
            throw ValidationException::withMessages(['deferUntil' => 'Give the date the deferral ends, or defer for good.']);
        }

        $donor->forceFill([
            'deferred_permanently' => $permanently,
            'deferred_until' => $permanently ? null : Carbon::parse($until)->toDateString(),
            'deferral_reason' => mb_substr(trim($reason), 0, 500),
        ])->save();
        AuditTrail::record($donor, AccessAction::Updated, 'Deferred', $user);

        return $donor;
    }

    /** Why the donor can't give blood on $day, or null if they can. */
    public static function ineligibility(BloodDonor $donor, CarbonInterface $day): ?string
    {
        if ($donor->isDeferredOn($day)) {
            return $donor->deferred_permanently ? 'This donor is deferred for good.' : 'This donor is deferred until '.$donor->deferred_until->format('d M Y').'.';
        }

        $age = $donor->date_of_birth?->diffInYears($day);

        if ($age === null || $age < self::MIN_AGE || $age > self::MAX_AGE) {
            return 'Donors are '.self::MIN_AGE.' to '.self::MAX_AGE.' years old.';
        }

        // A list that loaded withMax('donations', 'collected_at') saves a query per donor.
        $last = array_key_exists('donations_max_collected_at', $donor->getAttributes())
            ? $donor->donations_max_collected_at
            : BloodDonation::withoutGlobalScopes()->where('blood_donor_id', $donor->id)->max('collected_at');
        $interval = self::INTERVAL_DAYS[$donor->gender?->value ?? 'male'] ?? 90;

        if ($last !== null && Carbon::parse($last)->addDays($interval)->gt($day)) {
            return 'Last gave blood on '.Carbon::parse($last)->timezone(DoseSchedule::TIMEZONE)->format('d M Y').'; the next can be from '
                .Carbon::parse($last)->addDays($interval)->timezone(DoseSchedule::TIMEZONE)->format('d M Y').'.';
        }

        return null;
    }

    /** @return array<string, list<mixed>> */
    public static function donationRules(): array
    {
        return [
            'kind' => ['required', Rule::enum(DonationKind::class)],
            'for_patient_id' => ['nullable', 'integer'],
            'collected_at' => ['nullable', 'date'],
            'weight_kg' => ['required', 'numeric', 'min:20', 'max:250'],
            'hb' => ['required', 'numeric', 'min:3', 'max:25'],
            'bp_systolic' => ['required', 'integer', 'min:60', 'max:260'],
            'bp_diastolic' => ['required', 'integer', 'min:30', 'max:160'],
            'pulse' => ['required', 'integer', 'min:30', 'max:200'],
            'volume_ml' => ['required', 'integer', Rule::in([350, 450])],
            'donor_reaction' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Takes a donation and makes its bags, in quarantine until grouped and screened.
     *
     * @param  array<string, mixed>  $fields  donationRules() keys; collected_at in Pakistan time
     * @param  list<BloodComponent>  $components  whole blood alone, or the components separated from it
     */
    public static function collect(BloodDonor $donor, array $fields, array $components, User $user): BloodDonation
    {
        $data = validator($fields, self::donationRules())->validate();
        $at = empty($data['collected_at']) ? now() : Carbon::parse($data['collected_at'], DoseSchedule::TIMEZONE)->utc();

        if ($at->isFuture()) {
            throw ValidationException::withMessages(['collected_at' => 'That time hasn\'t come yet.']);
        }

        if (($why = self::ineligibility($donor, $at)) !== null) {
            throw ValidationException::withMessages(['donor' => $why]);
        }

        self::assertFit($data);
        $components = array_values(array_unique($components, SORT_REGULAR));

        if ($components === [] || (in_array(BloodComponent::WholeBlood, $components, true) && count($components) > 1)) {
            throw ValidationException::withMessages(['components' => 'Keep it as whole blood, or choose the components separated from it.']);
        }

        $patientId = DonationKind::from($data['kind']) === DonationKind::Replacement ? ($data['for_patient_id'] ?? null) : null;

        if ($patientId !== null && Patient::withoutGlobalScopes()->where('shop_id', $donor->shop_id)->whereKey($patientId)->doesntExist()) {
            throw ValidationException::withMessages(['for_patient_id' => 'Choose the patient they give for.']);
        }

        return DB::transaction(function () use ($donor, $data, $components, $at, $patientId, $user) {
            $donation = new BloodDonation([
                'blood_donor_id' => $donor->id,
                'kind' => $data['kind'],
                'for_patient_id' => $patientId,
                'collected_at' => $at,
                'weight_kg' => $data['weight_kg'],
                'hb' => $data['hb'],
                'bp_systolic' => $data['bp_systolic'],
                'bp_diastolic' => $data['bp_diastolic'],
                'pulse' => $data['pulse'],
                'volume_ml' => $data['volume_ml'],
                'donor_reaction' => trim((string) ($data['donor_reaction'] ?? '')) ?: null,
                'user_id' => $user->id,
            ]);
            $donation->shop_id = $donor->shop_id;
            $donation->donation_no = RegisterNumbers::next(BloodDonation::class, 'donation_no', 'DN', $donor->shop_id);
            $donation->save();

            foreach ($components as $component) {
                $unit = new BloodUnit([
                    'unit_no' => $donation->donation_no.'-'.$component->short(),
                    'blood_donation_id' => $donation->id,
                    'component' => $component,
                    'volume_ml' => $component === BloodComponent::WholeBlood ? $data['volume_ml'] : null,
                    'collected_at' => $at,
                    'expires_at' => $at->copy()->addDays($component->shelfDays()),
                    'status' => BloodUnitStatus::Quarantine,
                    'user_id' => $user->id,
                ]);
                $unit->shop_id = $donor->shop_id;
                $unit->save();
            }

            AuditTrail::record($donation, AccessAction::Created, $donation->donation_no, $user);

            return $donation;
        });
    }

    /** The bag's ABO and Rh grouping, which every unit from it takes. */
    public static function group(BloodDonation $donation, BloodGroup $group, User $user): BloodDonation
    {
        if ($donation->screening !== ScreeningResult::Pending) {
            throw ValidationException::withMessages(['group' => 'This donation has been screened; its grouping is final.']);
        }

        $donor = $donation->donor;

        if ($donor->blood_group !== null && $donor->blood_group !== $group) {
            throw ValidationException::withMessages(['group' => 'The donor\'s record says '.$donor->blood_group->label().'. Group the bag again, or correct the donor\'s record first.']);
        }

        return DB::transaction(function () use ($donation, $donor, $group, $user) {
            $donation->forceFill(['blood_group' => $group, 'grouped_by' => $user->id, 'grouped_at' => now()])->save();
            BloodUnit::withoutGlobalScopes()->where('blood_donation_id', $donation->id)->update(['blood_group' => $group->value]);

            if ($donor->blood_group === null) {
                $donor->forceFill(['blood_group' => $group])->save();
            }

            AuditTrail::record($donation, AccessAction::Updated, 'Grouped', $user);

            return $donation;
        });
    }

    /**
     * The infection screening, once, after grouping: every marker is required.
     *
     * @param  array<string, mixed>  $results  TtiMarker value => true when reactive
     */
    public static function screen(BloodDonation $donation, array $results, User $user): BloodDonation
    {
        if ($donation->blood_group === null) {
            throw ValidationException::withMessages(['screening' => 'Group the bag first.']);
        }

        if ($donation->screening !== ScreeningResult::Pending) {
            throw ValidationException::withMessages(['screening' => 'This donation is already screened.']);
        }

        $markers = [];

        foreach (TtiMarker::cases() as $marker) {
            if (! array_key_exists($marker->value, $results) || ! in_array($results[$marker->value], ['reactive', 'non_reactive'], true)) {
                throw ValidationException::withMessages(['results.'.$marker->value => 'Give the '.$marker->label().' result.']);
            }

            $markers[$marker->value] = $results[$marker->value];
        }

        $reactive = in_array('reactive', $markers, true);

        return DB::transaction(function () use ($donation, $markers, $reactive, $user) {
            $donation->forceFill([
                'tti_results' => $markers,
                'screening' => $reactive ? ScreeningResult::Reactive : ScreeningResult::NonReactive,
                'screened_by' => $user->id,
                'screened_at' => now(),
            ])->save();
            $units = BloodUnit::withoutGlobalScopes()->where('blood_donation_id', $donation->id)->where('status', BloodUnitStatus::Quarantine->value);

            if ($reactive) {
                $units->update(['status' => BloodUnitStatus::Discarded->value, 'discard_reason' => BloodDiscardReason::FailedScreening->value,
                    'discarded_at' => now(), 'discarded_by' => $user->id]);
                self::defer($donation->donor, null, true, 'Reactive on the screening of donation '.$donation->donation_no.'. Inform and refer the donor.', $user);
            } else {
                $units->update(['status' => BloodUnitStatus::Available->value]);
            }

            AuditTrail::record($donation, AccessAction::Updated, 'Screened', $user);

            return $donation;
        });
    }

    /** @param  array<string, mixed>  $data */
    protected static function assertFit(array $data): void
    {
        $problems = array_filter([
            'weight_kg' => (float) $data['weight_kg'] < self::MIN_WEIGHT_KG ? 'Donors weigh at least '.self::MIN_WEIGHT_KG.' kg.' : null,
            'hb' => (float) $data['hb'] < self::MIN_HB ? 'Haemoglobin is at least '.self::MIN_HB.' g/dL.' : null,
            'bp_systolic' => ! self::within((int) $data['bp_systolic'], self::SYSTOLIC) || ! self::within((int) $data['bp_diastolic'], self::DIASTOLIC)
                ? 'Blood pressure is '.implode('-', self::SYSTOLIC).' over '.implode('-', self::DIASTOLIC).'.' : null,
            'pulse' => ! self::within((int) $data['pulse'], self::PULSE) ? 'Pulse is '.implode('-', self::PULSE).' a minute.' : null,
        ]);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }

    /** @param  array{0: int, 1: int}  $range */
    protected static function within(int $value, array $range): bool
    {
        return $value >= $range[0] && $value <= $range[1];
    }
}
