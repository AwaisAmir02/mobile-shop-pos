<?php

namespace App\Actions;

use App\Enums\LeaveStatus;
use App\Models\Employee;
use App\Models\LeaveAllowance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Support\DoseSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff leave: the shop's leave types, each staff member's balance for the
 * year, and requests that are approved or rejected.
 *
 * - The leave year is the calendar year; a request is counted in the year it
 *   starts, and can't run into the next one.
 * - Days are calendar days from the first to the last (the shop's weekly
 *   days off aren't known), or half a day for a single day.
 * - The balance is the type's days a year (or the staff member's own
 *   allowance that year) less approved leave. A request over it can be made,
 *   but not approved; a type with no days a year has no limit.
 * - Only approved leave counts: StaffAttendance shows it, BookingSlots and
 *   Appointments keep the staff member off the calendar, and Payroll counts
 *   paid leave towards a daily wage.
 */
class Leaves
{
    /** @param  array{name?: mixed, days_per_year?: mixed, is_paid?: mixed, is_active?: mixed}  $fields */
    public static function saveType(int $shopId, array $fields, ?LeaveType $type = null): LeaveType
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:60', Rule::unique('leave_types', 'name')->where('shop_id', $shopId)->ignore($type?->id)],
            'days_per_year' => ['nullable', 'numeric', 'min:0.5', 'max:365'],
            'is_paid' => ['boolean'],
            'is_active' => ['boolean'],
        ], ['name.unique' => 'There is already a leave type with this name.'])->validate();

        $type ??= new LeaveType;
        $type->fill(['name' => trim($data['name']), 'days_per_year' => filled($data['days_per_year'] ?? null) ? round((float) $data['days_per_year'] * 2) / 2 : null,
            'is_paid' => (bool) ($data['is_paid'] ?? true), 'is_active' => (bool) ($data['is_active'] ?? true)]);
        $type->shop_id = $shopId;
        $type->save();

        return $type;
    }

    /** A different allowance for one staff member this year; blank goes back to the type's own days. */
    public static function setAllowance(Employee $employee, LeaveType $type, int $year, mixed $days): void
    {
        if (! filled($days)) {
            LeaveAllowance::withoutGlobalScopes()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('year', $year)->delete();

            return;
        }

        if (! is_numeric($days) || (float) $days < 0 || (float) $days > 365) {
            throw ValidationException::withMessages(['allowance' => 'Enter 0 to 365 days.']);
        }

        LeaveAllowance::withoutGlobalScopes()->updateOrCreate(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
            ['shop_id' => $employee->shop_id, 'days' => round((float) $days * 2) / 2]);
    }

    /** Asks for leave for $employee: by them, or for them by a manager. */
    public static function request(Employee $employee, array $fields, User $user): LeaveRequest
    {
        $data = validator($fields, [
            'leave_type_id' => ['required', 'integer'],
            'from_date' => ['required', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
            'half_day' => ['boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['to_date.after_or_equal' => 'The last day can\'t be before the first.'])->validate();

        $type = LeaveType::withoutGlobalScopes()->where('shop_id', $employee->shop_id)->where('is_active', true)->find($data['leave_type_id']);

        if ($type === null) {
            throw ValidationException::withMessages(['leave_type_id' => 'Choose the kind of leave.']);
        }

        $from = CarbonImmutable::parse($data['from_date']);
        $to = filled($data['to_date'] ?? null) ? CarbonImmutable::parse($data['to_date']) : $from;
        $half = (bool) ($data['half_day'] ?? false);

        if ($half && ! $from->eq($to)) {
            throw ValidationException::withMessages(['half_day' => 'Half a day is for a single day.']);
        }

        if ($from->year !== $to->year) {
            throw ValidationException::withMessages(['to_date' => 'Leave runs within one year: split it at the new year.']);
        }

        if (! $employee->is_active) {
            throw ValidationException::withMessages(['employee' => $employee->name.' isn\'t on the staff now.']);
        }

        return DB::transaction(function () use ($employee, $type, $from, $to, $half, $data, $user) {
            Employee::withoutGlobalScopes()->whereKey($employee->id)->lockForUpdate()->first();
            self::assertFree($employee, $from, $to);

            $request = new LeaveRequest([
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'half_day' => $half,
                'days' => $half ? 0.5 : (int) $from->diffInDays($to) + 1,
                'reason' => filled($data['reason'] ?? null) ? trim($data['reason']) : null,
                'requested_by' => $user->id,
            ]);
            $request->shop_id = $employee->shop_id;
            $request->save();

            return $request;
        });
    }

    public static function approve(LeaveRequest $request, User $user): LeaveRequest
    {
        return DB::transaction(function () use ($request, $user) {
            $request = LeaveRequest::withoutGlobalScopes()->lockForUpdate()->findOrFail($request->id);
            self::assertPending($request);
            $employee = Employee::withoutGlobalScopes()->lockForUpdate()->findOrFail($request->employee_id);
            $type = LeaveType::withoutGlobalScopes()->findOrFail($request->leave_type_id);
            $left = self::balance($employee, $type, $request->from_date->year);

            if ($left !== null && (float) $request->days > $left) {
                throw ValidationException::withMessages(['leave' => $employee->name.' has '.self::days($left).' of '.$type->name.' left this year, and asked for '
                    .self::days((float) $request->days).'. Give a bigger allowance first, or reject it.']);
            }

            self::assertFree($employee, $request->from_date->toImmutable(), $request->to_date->toImmutable(), $request->id);
            $request->forceFill(['status' => LeaveStatus::Approved, 'decided_by' => $user->id, 'decided_at' => now()])->save();

            return $request;
        });
    }

    public static function reject(LeaveRequest $request, ?string $note, User $user): LeaveRequest
    {
        self::assertPending($request);
        $request->forceFill(['status' => LeaveStatus::Rejected, 'decided_by' => $user->id, 'decided_at' => now(),
            'decision_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null])->save();

        return $request;
    }

    /** Withdrawn before it is decided, or approved leave called off before it starts. */
    public static function cancel(LeaveRequest $request, User $user): LeaveRequest
    {
        $started = $request->from_date->toDateString() <= now(DoseSchedule::TIMEZONE)->toDateString();

        if ($request->status === LeaveStatus::Approved && $started) {
            throw ValidationException::withMessages(['leave' => 'This leave has started; it can\'t be called off now.']);
        }

        if (! in_array($request->status, [LeaveStatus::Pending, LeaveStatus::Approved], true)) {
            throw ValidationException::withMessages(['leave' => 'This request is '.mb_strtolower($request->status->label()).'.']);
        }

        $request->forceFill(['status' => LeaveStatus::Cancelled, 'decided_by' => $user->id, 'decided_at' => now()])->save();

        return $request;
    }

    /** Days of $type left in $year, after approved leave; null for a type with no limit. */
    public static function balance(Employee $employee, LeaveType $type, int $year): ?float
    {
        $own = LeaveAllowance::withoutGlobalScopes()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)->where('year', $year)->value('days');
        $allowed = $own ?? $type->days_per_year;

        if ($allowed === null) {
            return null;
        }

        $taken = (float) LeaveRequest::withoutGlobalScopes()->where('employee_id', $employee->id)->where('leave_type_id', $type->id)
            ->where('status', LeaveStatus::Approved->value)->whereYear('from_date', $year)->sum('days');

        return round((float) $allowed - $taken, 1);
    }

    /**
     * balance() for many staff and types at once, in two queries: [employee id][type id] => days left, or null.
     *
     * @param  Collection<int, Employee>  $staff
     * @param  Collection<int, LeaveType>  $types
     * @return array<int, array<int, ?float>>
     */
    public static function balances(Collection $staff, Collection $types, int $year): array
    {
        $ids = $staff->pluck('id')->all();
        $own = LeaveAllowance::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('year', $year)->get()
            ->mapWithKeys(fn (LeaveAllowance $a) => [$a->employee_id.'-'.$a->leave_type_id => (float) $a->days]);
        $taken = LeaveRequest::withoutGlobalScopes()->whereIn('employee_id', $ids)->where('status', LeaveStatus::Approved->value)->whereYear('from_date', $year)
            ->groupBy('employee_id', 'leave_type_id')->selectRaw('employee_id, leave_type_id, SUM(days) as taken')->get()
            ->mapWithKeys(fn ($r) => [$r->employee_id.'-'.$r->leave_type_id => (float) $r->taken]);
        $out = [];

        foreach ($staff as $employee) {
            foreach ($types as $type) {
                $key = $employee->id.'-'.$type->id;
                $allowed = $own[$key] ?? ($type->days_per_year !== null ? (float) $type->days_per_year : null);
                $out[$employee->id][$type->id] = $allowed === null ? null : round($allowed - ($taken[$key] ?? 0), 1);
            }
        }

        return $out;
    }

    /**
     * Who is on approved leave on $date, by staff id.
     *
     * @return Collection<int, LeaveRequest>
     */
    public static function onLeave(int $shopId, string $date): Collection
    {
        return LeaveRequest::withoutGlobalScopes()->where('shop_id', $shopId)->approvedBetween($date, $date)
            ->with(['type' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name', 'is_paid')])->get()
            ->keyBy('employee_id');
    }

    /** Approved leave days between two dates (both included), paid or unpaid; half a day counts 0.5. */
    public static function daysBetween(Employee $employee, string $from, string $to, bool $paid): float
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        return round((float) LeaveRequest::withoutGlobalScopes()->where('employee_id', $employee->id)->approvedBetween($from, $to)
            ->whereIn('leave_type_id', LeaveType::withoutGlobalScopes()->where('shop_id', $employee->shop_id)->where('is_paid', $paid)->select('id'))->get()
            ->sum(function (LeaveRequest $r) use ($start, $end) {
                if ($r->half_day) {
                    return 0.5;
                }

                $first = $r->from_date->toImmutable()->max($start);
                $last = $r->to_date->toImmutable()->min($end);

                return (int) $first->diffInDays($last) + 1;
            }), 1);
    }

    public static function days(float $days): string
    {
        $text = rtrim(rtrim(number_format($days, 1), '0'), '.');

        return $text.' '.($days == 1.0 ? 'day' : 'days');
    }

    protected static function assertFree(Employee $employee, CarbonImmutable $from, CarbonImmutable $to, ?int $except = null): void
    {
        $clash = LeaveRequest::withoutGlobalScopes()->where('employee_id', $employee->id)
            ->whereIn('status', [LeaveStatus::Pending->value, LeaveStatus::Approved->value])
            ->whereDate('from_date', '<=', $to->toDateString())->whereDate('to_date', '>=', $from->toDateString())
            ->when($except, fn ($q) => $q->whereKeyNot($except))->first();

        if ($clash !== null) {
            throw ValidationException::withMessages(['from_date' => $employee->name.' already has leave asked for from '.$clash->from_date->format('d M')
                .' to '.$clash->to_date->format('d M Y').'.']);
        }
    }

    protected static function assertPending(LeaveRequest $request): void
    {
        if ($request->status !== LeaveStatus::Pending) {
            throw ValidationException::withMessages(['leave' => 'This request is already '.mb_strtolower($request->status->label()).'.']);
        }
    }
}
