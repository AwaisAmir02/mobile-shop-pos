<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\ArrivalMode;
use App\Enums\EmergencyOutcome;
use App\Enums\TriagePriority;
use App\Models\Admission;
use App\Models\EmergencyArrival;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The emergency room register. The desk logs the arrival (who, when, how
 * they came); the nurse sets the triage colour; the ER doctor takes the
 * patient and decides what happens next. Admitting the patient from the bed
 * board closes their arrival as admitted on its own. A death in the ER goes
 * in the death register as well (BirthsDeaths), from the same screen.
 * Taking the patient opens a visit for them: the ER doctor's notes,
 * prescription and tests go on it, and the desk bills it like an OPD visit.
 */
class EmergencyArrivals
{
    /** Outcomes the ER doctor closes an arrival with; Admitted comes from the admission itself. */
    public const CLOSING = [EmergencyOutcome::Discharged, EmergencyOutcome::Referred, EmergencyOutcome::Lama, EmergencyOutcome::Died, EmergencyOutcome::BroughtDead];

    /** @param  array<string, mixed>  $fields  arrived_at (Pakistan time), arrival_mode, brought_by, triage, complaint */
    public static function log(Patient $patient, array $fields, User $user): EmergencyArrival
    {
        $data = validator($fields, [
            'arrived_at' => ['nullable', 'date'],
            'arrival_mode' => ['required', Rule::enum(ArrivalMode::class)],
            'brought_by' => ['nullable', 'string', 'max:100'],
            'triage' => ['nullable', Rule::enum(TriagePriority::class)],
            'complaint' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        $at = empty($data['arrived_at']) ? now() : Carbon::parse($data['arrived_at'], DoseSchedule::TIMEZONE)->utc();

        if ($at->greaterThan(now()->addMinutes(5))) {
            throw ValidationException::withMessages(['arrived_at' => 'That time hasn\'t come yet.']);
        }

        return DB::transaction(function () use ($patient, $data, $at, $user) {
            if (EmergencyArrival::withoutGlobalScopes()->where('patient_id', $patient->id)->waiting()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['patient' => $patient->name.' is already in the ER.']);
            }

            $arrival = new EmergencyArrival([
                'patient_id' => $patient->id,
                'arrived_at' => $at,
                'arrival_mode' => $data['arrival_mode'],
                'brought_by' => trim((string) ($data['brought_by'] ?? '')) ?: null,
                'triage' => ($data['triage'] ?? null) ?: null,
                'triaged_at' => empty($data['triage']) ? null : now(),
                'complaint' => trim((string) ($data['complaint'] ?? '')) ?: null,
                'user_id' => $user->id,
            ]);
            $arrival->shop_id = $patient->shop_id;
            $arrival->er_no = RegisterNumbers::next(EmergencyArrival::class, 'er_no', 'ER', $patient->shop_id);
            $arrival->save();

            AuditTrail::record($arrival, AccessAction::Created, $arrival->er_no, $user);

            return $arrival;
        });
    }

    /** The triage colour, set or changed while they wait (a patient can get worse). */
    public static function triage(EmergencyArrival $arrival, TriagePriority $priority, User $user): EmergencyArrival
    {
        self::assertWaiting($arrival);
        $arrival->forceFill(['triage' => $priority, 'triaged_at' => now()])->save();
        AuditTrail::record($arrival, AccessAction::Updated, 'Triage '.$priority->value, $user);

        return $arrival;
    }

    /** The ER doctor takes the patient: the time they were first seen counts against the triage target. */
    public static function see(EmergencyArrival $arrival, int $doctorEmployeeId, User $user): EmergencyArrival
    {
        self::assertWaiting($arrival);

        if (Doctors::forEmployee($arrival->shop_id, $doctorEmployeeId) === null) {
            throw ValidationException::withMessages(['doctor' => 'Choose the doctor.']);
        }

        return DB::transaction(function () use ($arrival, $doctorEmployeeId, $user) {
            $arrival->forceFill(['employee_id' => $doctorEmployeeId, 'seen_at' => $arrival->seen_at ?? now()])->save();
            $visit = self::visitFor($arrival, $user);

            // A changed ER doctor takes over the visit while nothing is signed or billed on it.
            if ($visit->employee_id !== $doctorEmployeeId && ! $visit->isSigned() && $visit->sale_id === null) {
                $visit->forceFill(['employee_id' => $doctorEmployeeId, 'department_id' => Doctors::forEmployee($arrival->shop_id, $doctorEmployeeId)?->department_id])->save();
            }

            AuditTrail::record($arrival, AccessAction::Updated, 'Doctor assigned', $user);

            return $arrival;
        });
    }

    /** The arrival's visit, opened now if the doctor hasn't taken the patient yet (billing someone who left unseen). */
    public static function visitFor(EmergencyArrival $arrival, User $user): Visit
    {
        return DB::transaction(function () use ($arrival, $user) {
            $locked = EmergencyArrival::withoutGlobalScopes()->with('patient')->lockForUpdate()->findOrFail($arrival->id);
            $visit = $locked->visit_id ? Visit::withoutGlobalScopes()->find($locked->visit_id) : null;

            if ($visit === null) {
                $visit = Visits::start($locked->patient, $locked->employee_id, null, $user);

                if (filled($locked->complaint)) {
                    $visit->forceFill(['complaint' => $locked->complaint])->save();
                }

                $locked->forceFill(['visit_id' => $visit->id])->save();
                $arrival->setAttribute('visit_id', $visit->id);
            }

            return $visit;
        });
    }

    /** The complaint, written by the nurse or doctor while the patient is in the ER. */
    public static function note(EmergencyArrival $arrival, ?string $complaint, User $user): EmergencyArrival
    {
        self::assertWaiting($arrival);
        $arrival->forceFill(['complaint' => mb_substr(trim((string) $complaint), 0, 1000) ?: null])->save();
        AuditTrail::record($arrival, AccessAction::Updated, 'Complaint', $user);

        return $arrival;
    }

    public static function close(EmergencyArrival $arrival, EmergencyOutcome $outcome, ?string $referredTo, User $user, ?CarbonInterface $at = null): EmergencyArrival
    {
        self::assertWaiting($arrival);

        if (! in_array($outcome, self::CLOSING, true)) {
            throw ValidationException::withMessages(['outcome' => 'Admit the patient from the bed board: the ER register follows.']);
        }

        if ($outcome === EmergencyOutcome::Referred && trim((string) $referredTo) === '') {
            throw ValidationException::withMessages(['referredTo' => 'Say where they were referred.']);
        }

        $arrival->forceFill([
            'outcome' => $outcome,
            'outcome_at' => $at ? Carbon::instance($at) : now(),
            'referred_to' => $outcome === EmergencyOutcome::Referred ? mb_substr(trim((string) $referredTo), 0, 150) : null,
        ])->save();
        AuditTrail::record($arrival, AccessAction::Updated, $outcome->label(), $user);

        return $arrival;
    }

    /** Called when the patient is admitted: their arrival waiting in the ER closes as admitted, with the admission. */
    public static function admitted(Admission $admission, User $user): void
    {
        $arrival = EmergencyArrival::withoutGlobalScopes()->where('patient_id', $admission->patient_id)->waiting()->latest('arrived_at')->first();

        if ($arrival === null) {
            return;
        }

        $arrival->forceFill(['outcome' => EmergencyOutcome::Admitted, 'outcome_at' => $admission->admitted_at, 'admission_id' => $admission->id])->save();
        AuditTrail::record($arrival, AccessAction::Updated, 'Admitted '.$admission->admission_no, $user);
    }

    protected static function assertWaiting(EmergencyArrival $arrival): void
    {
        if (! $arrival->isWaiting()) {
            throw ValidationException::withMessages(['arrival' => 'This patient has left the ER ('.$arrival->outcome->label().').']);
        }
    }
}
