<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\BirthOutcome;
use App\Enums\DeliveryMethod;
use App\Enums\Gender;
use App\Models\Admission;
use App\Models\BirthRecord;
use App\Models\DeathRecord;
use App\Models\EmergencyArrival;
use App\Models\Patient;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\Icd10;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The hospital's birth and death registers. A birth is written against the
 * mother's admission, one line per baby; a death against the admission or
 * the ER arrival it happened in, once per person, with the certifying
 * doctor, the cause and its ICD-10 code, and the next of kin. The birth slip
 * and death certificate print from them; the family takes those to the
 * union council or NADRA. Corrections are amendments (RegisterCorrections).
 */
class BirthsDeaths
{
    public const BIRTH_LABELS = ['born_at' => 'Born at', 'gender' => 'Sex', 'weight_grams' => 'Weight (g)', 'delivery' => 'Delivery', 'outcome' => 'Outcome',
        'father_name' => 'Father', 'employee_id' => 'Doctor', 'notes' => 'Notes'];

    public const DEATH_LABELS = ['died_at' => 'Died at', 'cause' => 'Cause of death', 'icd_code' => 'ICD-10 code', 'icd_label' => 'ICD-10 name',
        'employee_id' => 'Certifying doctor', 'next_of_kin' => 'Next of kin', 'kin_relation' => 'Relation', 'kin_phone' => 'Kin\'s phone',
        'kin_cnic' => 'Kin\'s CNIC', 'body_handed_to' => 'Body handed to', 'body_handed_at' => 'Handed over at'];

    /** @return array<string, list<mixed>> */
    public static function birthRules(): array
    {
        return [
            'born_at' => ['required', 'date'],
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'weight_grams' => ['nullable', 'integer', 'min:300', 'max:7000'],
            'delivery' => ['required', Rule::enum(DeliveryMethod::class)],
            'outcome' => ['required', Rule::enum(BirthOutcome::class)],
            'father_name' => ['nullable', 'string', 'max:100'],
            'employee_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, list<mixed>> */
    public static function deathRules(): array
    {
        return [
            'died_at' => ['required', 'date'],
            'cause' => ['nullable', 'string', 'max:1000'],
            'icd_code' => ['nullable', 'string', 'max:10'],
            'employee_id' => ['required', 'integer'],
            'next_of_kin' => ['nullable', 'string', 'max:100'],
            'kin_relation' => ['nullable', 'string', 'max:30'],
            'kin_phone' => ['nullable', 'string', 'max:20'],
            'kin_cnic' => ['nullable', 'string', 'regex:/^\d{5}-?\d{7}-?\d$/'],
            'body_handed_to' => ['nullable', 'string', 'max:100'],
            'body_handed_at' => ['nullable', 'date'],
        ];
    }

    /** @param  array<string, mixed>  $fields  birthRules() keys; born_at in Pakistan time */
    public static function birth(Admission $admission, array $fields, User $user): BirthRecord
    {
        $data = self::cleanBirth($admission, $fields);

        return DB::transaction(function () use ($admission, $data, $user) {
            $record = new BirthRecord($data + ['admission_id' => $admission->id, 'mother_patient_id' => $admission->patient_id, 'user_id' => $user->id]);
            $record->shop_id = $admission->shop_id;
            $record->record_no = RegisterNumbers::next(BirthRecord::class, 'record_no', 'BR', $admission->shop_id);
            $record->save();

            AuditTrail::record($record, AccessAction::Created, $record->record_no, $user);

            return $record;
        });
    }

    /** @param  array<string, mixed>  $fields  deathRules() keys; times in Pakistan time */
    public static function death(Patient $patient, array $fields, ?Admission $admission, ?EmergencyArrival $arrival, User $user): DeathRecord
    {
        foreach ([$admission, $arrival] as $from) {
            if ($from !== null && $from->patient_id !== $patient->id) {
                throw ValidationException::withMessages(['death' => 'That record is another patient\'s.']);
            }
        }

        $data = self::cleanDeath($patient->shop_id, $fields);

        if ($admission !== null && $data['died_at']->lessThan($admission->admitted_at->copy()->subMinute())) {
            throw ValidationException::withMessages(['died_at' => 'That is before the admission.']);
        }

        return DB::transaction(function () use ($patient, $data, $admission, $arrival, $user) {
            if (DeathRecord::withoutGlobalScopes()->where('shop_id', $patient->shop_id)->where('patient_id', $patient->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['death' => $patient->name.'\'s death is already on the register.']);
            }

            $record = new DeathRecord($data + [
                'patient_id' => $patient->id,
                'admission_id' => $admission?->id,
                'emergency_arrival_id' => $arrival?->id,
                'user_id' => $user->id,
            ]);
            $record->shop_id = $patient->shop_id;
            $record->record_no = RegisterNumbers::next(DeathRecord::class, 'record_no', 'DR', $patient->shop_id);
            $record->save();

            AuditTrail::record($record, AccessAction::Created, $record->record_no, $user);

            return $record;
        });
    }

    /** @param  array<string, mixed>  $fields  birthRules() keys */
    public static function correctBirth(BirthRecord $record, array $fields, ?string $reason, User $user): int
    {
        return RegisterCorrections::apply($record, self::cleanBirth($record->admission, $fields), $reason, $user, self::BIRTH_LABELS);
    }

    /** @param  array<string, mixed>  $fields  deathRules() keys */
    public static function correctDeath(DeathRecord $record, array $fields, ?string $reason, User $user): int
    {
        return RegisterCorrections::apply($record, self::cleanDeath($record->shop_id, $fields), $reason, $user, self::DEATH_LABELS);
    }

    /** @return array<string, mixed> */
    protected static function cleanBirth(Admission $admission, array $fields): array
    {
        $data = validator($fields, self::birthRules(), ['delivery.required' => 'Choose how the baby was delivered.'])->validate();
        $data['born_at'] = self::time($data['born_at'], 'born_at');

        if ($admission->patient?->gender === Gender::Male) {
            throw ValidationException::withMessages(['born_at' => 'A birth goes on the mother\'s admission.']);
        }

        if ($data['born_at']->lessThan($admission->admitted_at->copy()->subMinute())) {
            throw ValidationException::withMessages(['born_at' => 'That is before the mother was admitted.']);
        }

        $data['employee_id'] = self::doctor($admission->shop_id, $data['employee_id'] ?? null);

        return self::trimmed($data);
    }

    /** @return array<string, mixed> */
    protected static function cleanDeath(int $shopId, array $fields): array
    {
        $data = validator($fields, self::deathRules(), ['employee_id.required' => 'Choose the doctor who certifies the death.',
            'kin_cnic.regex' => 'A CNIC has 13 digits, like 35202-1234567-1.'])->validate();
        $data['died_at'] = self::time($data['died_at'], 'died_at');
        $data['body_handed_at'] = empty($data['body_handed_at']) ? null : self::time($data['body_handed_at'], 'body_handed_at');
        $data['employee_id'] = self::doctor($shopId, $data['employee_id']);
        $data['kin_cnic'] = empty($data['kin_cnic']) ? null : Patient::formatCnic($data['kin_cnic']);
        $data['icd_code'] = Icd10::normalize($data['icd_code'] ?? null);

        if ($data['icd_code'] !== null && ! Icd10::isValid($data['icd_code'])) {
            throw ValidationException::withMessages(['icd_code' => 'That isn\'t an ICD-10 code (like I21.9).']);
        }

        $data['icd_label'] = Icd10::label($data['icd_code']);

        return self::trimmed($data);
    }

    protected static function time(string $typed, string $field): Carbon
    {
        $at = Carbon::parse($typed, DoseSchedule::TIMEZONE)->utc();

        if ($at->greaterThan(now()->addMinutes(5))) {
            throw ValidationException::withMessages([$field => 'That time hasn\'t come yet.']);
        }

        return $at;
    }

    protected static function doctor(int $shopId, mixed $employeeId): ?int
    {
        if (empty($employeeId)) {
            return null;
        }

        if (Doctors::forEmployee($shopId, (int) $employeeId) === null) {
            throw ValidationException::withMessages(['employee_id' => 'Choose a doctor.']);
        }

        return (int) $employeeId;
    }

    /** @return array<string, mixed> */
    protected static function trimmed(array $data): array
    {
        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
    }
}
