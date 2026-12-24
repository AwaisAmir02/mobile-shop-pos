<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\MlcCaseType;
use App\Models\Admission;
use App\Models\EmergencyArrival;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The medico-legal register: a case the police must hear of (an injury,
 * poisoning, assault), raised from the ER arrival or the admission it came
 * in with, so that record carries the MLC flag. The police details are often
 * filled in later, when the officer comes; the doctor's findings are
 * encrypted. Corrections are amendments (RegisterCorrections).
 */
class MedicoLegalCases
{
    public const LABELS = ['case_type' => 'Case type', 'incident_at' => 'When it happened', 'brought_by' => 'Brought by', 'police_station' => 'Police station',
        'police_informed_at' => 'Police informed at', 'officer_name' => 'Officer', 'officer_rank' => 'Rank', 'officer_number' => 'Belt / badge no.',
        'docket_no' => 'Docket / rapat no.', 'findings' => 'Findings', 'employee_id' => 'Medical officer'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'case_type' => ['required', Rule::enum(MlcCaseType::class)],
            'incident_at' => ['nullable', 'date'],
            'brought_by' => ['nullable', 'string', 'max:100'],
            'police_station' => ['nullable', 'string', 'max:100'],
            'police_informed_at' => ['nullable', 'date'],
            'officer_name' => ['nullable', 'string', 'max:100'],
            'officer_rank' => ['nullable', 'string', 'max:40'],
            'officer_number' => ['nullable', 'string', 'max:30'],
            'docket_no' => ['nullable', 'string', 'max:40'],
            'findings' => ['nullable', 'string', 'max:4000'],
            'employee_id' => ['nullable', 'integer'],
        ];
    }

    /** @param  array<string, mixed>  $fields  rules() keys; times in Pakistan time */
    public static function open(Patient $patient, array $fields, ?EmergencyArrival $arrival, ?Admission $admission, User $user): MedicoLegalCase
    {
        if ($arrival === null && $admission === null) {
            throw ValidationException::withMessages(['case' => 'Raise an MLC from the ER arrival or the admission.']);
        }

        foreach ([$arrival, $admission] as $from) {
            if ($from !== null && $from->patient_id !== $patient->id) {
                throw ValidationException::withMessages(['case' => 'That record is another patient\'s.']);
            }
        }

        $data = self::clean($patient->shop_id, $fields);

        return DB::transaction(function () use ($patient, $data, $arrival, $admission, $user) {
            // An admission from the ER carries the ER arrival's case, and the other way round.
            $arrival ??= $admission ? EmergencyArrival::withoutGlobalScopes()->where('admission_id', $admission->id)->first() : null;
            $admission ??= $arrival?->admission_id ? Admission::withoutGlobalScopes()->find($arrival->admission_id) : null;
            $existing = self::for($admission, $arrival, lock: true);

            if ($existing !== null) {
                throw ValidationException::withMessages(['case' => 'This is already on the MLC register as '.$existing->mlc_no.'.']);
            }

            $case = new MedicoLegalCase($data + [
                'patient_id' => $patient->id,
                'emergency_arrival_id' => $arrival?->id,
                'admission_id' => $admission?->id,
                'reported_at' => now(),
                'user_id' => $user->id,
            ]);
            $case->shop_id = $patient->shop_id;
            $case->mlc_no = RegisterNumbers::next(MedicoLegalCase::class, 'mlc_no', 'MLC', $patient->shop_id);
            $case->save();

            AuditTrail::record($case, AccessAction::Created, $case->mlc_no, $user);

            return $case;
        });
    }

    /** @param  array<string, mixed>  $fields  rules() keys */
    public static function correct(MedicoLegalCase $case, array $fields, ?string $reason, User $user): int
    {
        return RegisterCorrections::apply($case, self::clean($case->shop_id, $fields), $reason, $user, self::LABELS);
    }

    /** The case an admission or ER arrival carries, if any. */
    public static function for(?Admission $admission = null, ?EmergencyArrival $arrival = null, bool $lock = false): ?MedicoLegalCase
    {
        if ($admission === null && $arrival === null) {
            return null;
        }

        return MedicoLegalCase::withoutGlobalScopes()
            ->where(fn ($q) => $q->when($admission, fn ($q) => $q->orWhere('admission_id', $admission->id)
                ->orWhereIn('emergency_arrival_id', EmergencyArrival::withoutGlobalScopes()->select('id')->where('admission_id', $admission->id)))
                ->when($arrival, fn ($q) => $q->orWhere('emergency_arrival_id', $arrival->id)))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /** @return array<string, mixed> */
    protected static function clean(int $shopId, array $fields): array
    {
        $data = validator($fields, self::rules(), ['case_type.required' => 'Choose the kind of case.'])->validate();

        foreach (['incident_at', 'police_informed_at'] as $time) {
            $data[$time] = empty($data[$time]) ? null : Carbon::parse($data[$time], DoseSchedule::TIMEZONE)->utc();

            if ($data[$time] !== null && $data[$time]->greaterThan(now()->addMinutes(5))) {
                throw ValidationException::withMessages([$time => 'That time hasn\'t come yet.']);
            }
        }

        if (! empty($data['employee_id']) && Doctors::forEmployee($shopId, (int) $data['employee_id']) === null) {
            throw ValidationException::withMessages(['employee_id' => 'Choose a doctor.']);
        }

        $data['employee_id'] = empty($data['employee_id']) ? null : (int) $data['employee_id'];

        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data);
    }
}
