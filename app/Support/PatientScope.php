<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which patients' clinical records a signed-in user may open: the one
 * question every clinical screen asks. ClassScope's shape (a role flag,
 * roles.own_patients_only, read through the user's staff record), but its
 * own rule: a patient is a doctor's own when the doctor has seen them
 * (a visit), has them booked (an appointment), is attending their admission,
 * is operating on them or took them in the emergency room. Not memoized, for
 * the same reason as ClassScope.
 *
 * Only clinical records are scoped. The front desk's patient list, tokens
 * and bills aren't records of care, and the clinical permission is what
 * keeps a receptionist out of the notes. The owner, and every other role,
 * sees all. A doctor with no patients sees none, never everything.
 */
class PatientScope
{
    public static function isLimited(?User $user): bool
    {
        return $user !== null && ! $user->is_owner && (bool) $user->role?->own_patients_only;
    }

    /** @param  Builder<Patient>  $patients */
    public static function apply(Builder $patients, ?User $user): Builder
    {
        if (! self::isLimited($user)) {
            return $patients;
        }

        $staff = self::employeeIds($user);

        return $patients->where(fn (Builder $q) => $q
            ->whereIn('patients.id', fn ($s) => $s->select('patient_id')->from('visits')->whereIn('employee_id', $staff))
            ->orWhereIn('patients.id', fn ($s) => $s->select('patient_id')->from('appointments')->whereNotNull('patient_id')->whereIn('employee_id', $staff))
            ->orWhereIn('patients.id', fn ($s) => $s->select('patient_id')->from('admissions')->whereIn('employee_id', $staff))
            ->orWhereIn('patients.id', fn ($s) => $s->select('patient_id')->from('theatre_bookings')->whereIn('employee_id', $staff))
            ->orWhereIn('patients.id', fn ($s) => $s->select('patient_id')->from('emergency_arrivals')->whereIn('employee_id', $staff)));
    }

    public static function allows(?User $user, Patient $patient): bool
    {
        return ! self::isLimited($user) || self::apply(Patient::withoutGlobalScopes()->whereKey($patient->id), $user)->exists();
    }

    /** The user's own staff record, or null: a limited user without one sees no patients. */
    public static function employeeIdFor(?User $user): ?int
    {
        return $user === null ? null : Employee::withoutGlobalScopes()->where('shop_id', $user->shop_id)->where('user_id', $user->id)->value('id');
    }

    /** @return list<int> */
    protected static function employeeIds(User $user): array
    {
        return Employee::withoutGlobalScopes()->where('shop_id', $user->shop_id)->where('user_id', $user->id)->pluck('id')->all() ?: [0];
    }
}
