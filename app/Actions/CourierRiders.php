<?php

namespace App\Actions;

use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Employee;
use App\Models\Pickup;
use App\Models\RunSheet;
use App\Models\Shop;
use App\Models\User;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * A courier's riders (Courier group C2). Each is one of the shop's staff
 * (Employee: new, or someone already there). They can have a login of their
 * own (users.is_rider), which opens only their parcels on a phone and doesn't
 * count against the plan's staff users (owner, 2026-12-21); or use a login
 * the shop already has, for an owner or office person who also delivers.
 */
class CourierRiders
{
    public const LOGIN_NONE = 'none';

    public const LOGIN_OWN = 'own';

    public const LOGIN_TEAM = 'team';

    /**
     * @param  array{employee_id?: mixed, name?: ?string, phone?: ?string, vehicle?: ?string, is_active?: bool, login?: string, login_name?: ?string, password?: ?string, user_id?: mixed, branch_id?: mixed}  $data
     *     login_name: the mobile number or email they sign in with; password: needed for a new login, else blank keeps it
     */
    public static function save(Shop $shop, array $data, ?CourierRider $rider = null): CourierRider
    {
        $login = $data['login'] ?? self::LOGIN_NONE;
        $active = (bool) ($data['is_active'] ?? true);
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        $phone = trim((string) ($data['phone'] ?? ''));

        return DB::transaction(function () use ($shop, $data, $rider, $login, $active, $name, $phone) {
            $employee = self::employee($shop, $data, $rider, $name, $phone);
            $rider ??= new CourierRider(['shop_id' => $shop->id, 'branch_id' => BranchContext::current()->recordingBranchIdFor($shop->id)]);
            $branchId = self::homeBranch($shop, $data, $rider);
            $user = match ($login) {
                self::LOGIN_OWN => self::ownLogin($shop, $rider, $employee, $data),
                self::LOGIN_TEAM => self::teamLogin($shop, $rider, $data),
                default => null,
            };
            $previous = $rider->user;

            $rider->fill(['employee_id' => $employee->id, 'user_id' => $user?->id, 'vehicle' => filled($data['vehicle'] ?? null) ? mb_substr(trim($data['vehicle']), 0, 60) : null, 'is_active' => $active] + ($branchId !== null ? ['branch_id' => $branchId] : []))->save();

            if ($branchId !== null && $employee->branch_id !== $branchId) {
                $employee->update(['branch_id' => $branchId]);
            }

            // A rider's own login works only while they do; a team member's login is the Team screen's business.
            foreach (array_filter([$previous, $user]) as $account) {
                if ($account->is_rider) {
                    $account->update(['is_active' => $active && $account->id === $user?->id]);
                }
            }

            if ($user !== null && $employee->user_id === null) {
                $employee->update(['user_id' => $user->id]);
            }

            return $rider->refresh();
        });
    }

    /** Someone added by mistake. Anyone who has carried a parcel stays, switched off. */
    public static function remove(CourierRider $rider): void
    {
        if (RunSheet::withoutGlobalScopes()->where('courier_rider_id', $rider->id)->exists() || Consignment::withoutGlobalScopes()->where('courier_rider_id', $rider->id)->exists() || Pickup::withoutGlobalScopes()->where('courier_rider_id', $rider->id)->exists()) {
            throw ValidationException::withMessages(['rider' => $rider->name().' has parcels on record. Switch them off instead.']);
        }

        DB::transaction(function () use ($rider) {
            $user = $rider->user;
            $rider->delete();

            if ($user?->is_rider) {
                Employee::withoutGlobalScopes()->where('user_id', $user->id)->update(['user_id' => null]);
                $user->delete();
            }
        });
    }

    /** The branch they work from, in a network (null elsewhere: nothing changes). Moving one waits until their parcels and cash are in, which belong to the branch they left with. */
    protected static function homeBranch(Shop $shop, array $data, CourierRider $rider): ?int
    {
        if (! CourierNetwork::usedBy($shop)) {
            return null;
        }

        $current = $rider->exists ? $rider->homeBranchId() : null;
        $chosen = BranchContext::current()->restrictedBranchId() ?? (int) ($data['branch_id'] ?? 0) ?: ($current ?? BranchContext::current()->recordingBranchIdFor($shop->id));
        $branchId = $chosen === $current ? $current : ParcelHubs::branch($shop->id, $chosen, 'branch_id')->id;

        if ($current !== null && $branchId !== $current && (RunSheets::openFor($rider) !== null || CodDeposits::heldBy($rider) > 0)) {
            throw ValidationException::withMessages(['branch_id' => $rider->name().' still has parcels or cash of '.ParcelHubs::branchName($current).'. Close their run sheet and take their cash first.']);
        }

        return $branchId;
    }

    protected static function employee(Shop $shop, array $data, ?CourierRider $rider, string $name, string $phone): Employee
    {
        if ($rider?->exists) {
            $employee = $rider->employee;
        } elseif (filled($data['employee_id'] ?? null)) {
            $employee = Employee::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->find((int) $data['employee_id'])
                ?? throw ValidationException::withMessages(['employee_id' => 'Choose one of your staff.']);

            if (CourierRider::withoutGlobalScopes()->where('employee_id', $employee->id)->exists()) {
                throw ValidationException::withMessages(['employee_id' => $employee->name.' is already a rider.']);
            }

            return $employee;
        } else {
            $employee = new Employee(['shop_id' => $shop->id, 'designation' => 'Rider', 'rate' => 0]);
        }

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter the rider\'s name.']);
        }

        if ($phone !== '' && PhoneNumber::normalize($phone) === null) {
            throw ValidationException::withMessages(['phone' => 'Enter a phone number like 0300 1234567.']);
        }

        $employee->fill(['name' => $name, 'phone' => $phone !== '' ? $phone : null])->save();

        return $employee;
    }

    protected static function ownLogin(Shop $shop, CourierRider $rider, Employee $employee, array $data): User
    {
        $user = $rider->user?->is_rider ? $rider->user : null;
        $loginName = trim((string) ($data['login_name'] ?? ''));
        $isPhone = PhoneNumber::isPakistaniMobile($loginName);
        $value = $isPhone ? PhoneNumber::normalize($loginName) : mb_strtolower($loginName);

        if (! $isPhone && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['login_name' => 'Enter their mobile number or email.']);
        }

        if (User::where($isPhone ? 'phone' : 'email', $value)->when($user, fn ($q) => $q->whereKeyNot($user->id))->exists()) {
            throw ValidationException::withMessages(['login_name' => 'This is already used by another login.']);
        }

        $password = (string) ($data['password'] ?? '');

        if ($user === null || $password !== '') {
            $check = Validator::make(['password' => $password], ['password' => ['required', Password::defaults()]]);

            if ($check->fails()) {
                throw ValidationException::withMessages(['password' => $check->errors()->first('password')]);
            }
        }

        $user ??= new User(['shop_id' => $shop->id, 'is_rider' => true, 'is_owner' => false]);
        $user->fill(['name' => $employee->name, 'phone' => $isPhone ? $value : null, 'email' => $isPhone ? null : $value] + ($password !== '' ? ['password' => Hash::make($password)] : []));
        $user->save();

        return $user;
    }

    protected static function teamLogin(Shop $shop, CourierRider $rider, array $data): User
    {
        $user = User::where('shop_id', $shop->id)->where('is_rider', false)->where('is_active', true)->find((int) ($data['user_id'] ?? 0))
            ?? throw ValidationException::withMessages(['user_id' => 'Choose who from your team this is.']);

        if (CourierRider::withoutGlobalScopes()->where('user_id', $user->id)->when($rider->exists, fn ($q) => $q->whereKeyNot($rider->id))->exists()) {
            throw ValidationException::withMessages(['user_id' => $user->name.' is already another rider\'s login.']);
        }

        return $user;
    }
}
