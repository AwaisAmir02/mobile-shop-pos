<?php

namespace Tests\Concerns;

use App\Actions\Doctors;
use App\Actions\Patients;
use App\Enums\ShopScreen;
use App\Http\Middleware\EndIdleClinicalSession;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\Patient;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use App\Support\TwoFactor;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A clinic or hospital (Health group tests): the owner signed in, with the
 * second step passed (clinical users need it), and Dr Ayesha Khan (fee
 * Rs 1,500, 40% share). Asad Ali (03001234567) pays for himself; his son
 * Bilal (born 2018) is on his account. Today is 10 Nov 2026, midday.
 */
trait HealthFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected Doctor $ayesha;

    protected Patient $asad;

    protected Patient $bilal;

    protected function openClinic(string $category = 'clinic', array $attributes = []): void
    {
        Carbon::setTestNow('2026-11-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Shifa '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);
        $this->passSecondStep($this->owner);

        $this->ayesha = Doctors::save($this->shop->id, ['name' => 'Ayesha Khan', 'phone' => '03111111111', 'registration_no' => 'PMDC-12345-P',
            'qualifications' => 'MBBS, FCPS', 'consultation_fee' => 1500, 'share_percent' => 40]);

        $this->asad = Patients::register($this->shop->id, ['name' => 'Asad Ali', 'phone' => '03001234567', 'gender' => 'male', 'age' => 40]);
        $this->bilal = Patients::register($this->shop->id, ['name' => 'Bilal Asad', 'gender' => 'male', 'date_of_birth' => '2018-03-01', 'relation' => 'Son'],
            ['customer_id' => $this->asad->customer_id]);
    }

    /**
     * A staff member with a role of these screens, optionally limited to their own
     * patients and linked to a staff record (a doctor's Employee).
     *
     * @param  list<ShopScreen>  $screens
     */
    protected function staffUser(array $screens, bool $ownPatientsOnly = false, ?int $employeeId = null): User
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Role '.Str::random(4),
            'permissions' => array_map(fn (ShopScreen $s) => $s->value, $screens), 'own_patients_only' => $ownPatientsOnly]);
        $user = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);

        if ($employeeId !== null) {
            Employee::withoutGlobalScopes()->whereKey($employeeId)->update(['user_id' => $user->id]);
        }

        return $user;
    }

    /** The session as if the user had typed their authenticator code. */
    protected function passSecondStep(User $user): void
    {
        $this->withSession([TwoFactor::SESSION_KEY => $user->id, EndIdleClinicalSession::KEY => now()->getTimestamp()]);
    }
}
