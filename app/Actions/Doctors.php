<?php

namespace App\Actions;

use App\Enums\CommissionKind;
use App\Enums\CommissionTarget;
use App\Models\Department;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\StaffCommissionRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A doctor is a staff member (Employee) with a profile: the registration
 * number printed on prescriptions, the consultation fee that fills the bill's
 * consultation line, and a share. The share is kept as the doctor's own
 * commission rule on consultations, so Staff Earnings pays it with everything
 * else and there is one place that works pay out.
 */
class Doctors
{
    /**
     * @param  array{employee_id?: ?int, name?: ?string, phone?: ?string, department_id?: ?int, specialty?: ?string, qualifications?: ?string,
     *     registration_no?: ?string, consultation_fee?: mixed, share_percent?: mixed, is_active?: bool}  $fields
     */
    public static function save(int $shopId, array $fields, ?Doctor $doctor = null): Doctor
    {
        return DB::transaction(function () use ($shopId, $fields, $doctor) {
            $employee = $doctor?->employee ?? self::employeeFor($shopId, $fields);
            $departmentId = ! empty($fields['department_id']) ? (int) $fields['department_id'] : null;

            if ($departmentId !== null && ! Department::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($departmentId)->exists()) {
                throw ValidationException::withMessages(['department_id' => 'Choose one of your departments.']);
            }

            $share = isset($fields['share_percent']) && $fields['share_percent'] !== '' && $fields['share_percent'] !== null ? round((float) $fields['share_percent'], 2) : null;

            if ($share !== null && ($share < 0 || $share > 100)) {
                throw ValidationException::withMessages(['share_percent' => 'The share is a percentage from 0 to 100.']);
            }

            $doctor ??= new Doctor(['employee_id' => $employee->id]);
            $doctor->shop_id = $shopId;
            $doctor->fill([
                'department_id' => $departmentId,
                'specialty' => self::text($fields['specialty'] ?? null, 80),
                'qualifications' => self::text($fields['qualifications'] ?? null, 120),
                'registration_no' => self::text($fields['registration_no'] ?? null, 40),
                'consultation_fee' => max(0, round((float) ($fields['consultation_fee'] ?? 0), 2)),
                'share_percent' => $share,
                'is_active' => (bool) ($fields['is_active'] ?? true),
            ])->save();

            // Bookable on the OPD and the online booking page.
            if (! $employee->takes_appointments) {
                $employee->update(['takes_appointments' => true]);
            }

            self::syncShare($doctor);

            return $doctor->load('employee', 'department');
        });
    }

    /** The doctor's own consultation-share rule follows their profile. */
    public static function syncShare(Doctor $doctor): void
    {
        $rule = StaffCommissionRule::withoutGlobalScopes()->where('shop_id', $doctor->shop_id)
            ->where('employee_id', $doctor->employee_id)->where('target', CommissionTarget::Consultations->value)->first();

        if ($doctor->share_percent === null) {
            $rule?->delete();

            return;
        }

        $rule ??= new StaffCommissionRule(['employee_id' => $doctor->employee_id, 'target' => CommissionTarget::Consultations]);
        $rule->shop_id = $doctor->shop_id;
        $rule->fill(['kind' => CommissionKind::Percent, 'value' => $doctor->share_percent, 'is_active' => $doctor->is_active])->save();
    }

    /** The doctor seeing a visit, or null when the staff member has no profile. */
    public static function forEmployee(int $shopId, ?int $employeeId): ?Doctor
    {
        return $employeeId === null ? null : Doctor::withoutGlobalScopes()->with('employee')->where('shop_id', $shopId)->where('employee_id', $employeeId)->first();
    }

    protected static function employeeFor(int $shopId, array $fields): Employee
    {
        if (! empty($fields['employee_id'])) {
            $employee = Employee::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $fields['employee_id']);

            if ($employee === null) {
                throw ValidationException::withMessages(['employee_id' => 'Choose one of your staff.']);
            }

            if (Doctor::withoutGlobalScopes()->where('employee_id', $employee->id)->exists()) {
                throw ValidationException::withMessages(['employee_id' => $employee->name.' already has a doctor profile.']);
            }

            return $employee;
        }

        $name = trim((string) ($fields['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Type the doctor\'s name, or choose a staff member.']);
        }

        $employee = new Employee([
            'name' => mb_substr($name, 0, 100),
            'phone' => self::text($fields['phone'] ?? null, 20),
            'designation' => 'Doctor',
            // A visiting doctor is paid their share only; the owner sets a salary on Payroll if there is one.
            'rate' => 0,
            'is_active' => true,
            'takes_appointments' => true,
        ]);
        $employee->shop_id = $shopId;
        $employee->save();

        return $employee;
    }

    protected static function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
