<?php

namespace Tests\Concerns;

use App\Models\Enquiry;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/** A shop of any sub-type with its owner signed in, and enquiries written the way the screen writes them. */
trait EnquiryFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected function openShop(string $category, array $attributes = []): void
    {
        // Midday UTC: the shop's day (Karachi) and the server's day agree.
        Carbon::setTestNow('2026-11-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Enquiry test '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->shop->refresh();
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);
    }

    /** @param  array<string, mixed>  $fields  App\Actions\Enquiries::rules() keys */
    protected function enquiry(array $fields = []): Enquiry
    {
        return \App\Actions\Enquiries::save(null, $this->shop->fresh(), $fields + [
            'name' => 'Usman Tariq',
            'phone' => '0300 1112233',
            'source' => 'phone',
            'interest' => 'Prices for 500 units a month',
        ], $this->owner->id);
    }

    /** A staff login with these screens. */
    protected function staff(array $permissions): User
    {
        $role = \App\Models\Role::create(['shop_id' => $this->shop->id, 'name' => 'Staff '.uniqid(), 'permissions' => $permissions]);

        return User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
    }
}
