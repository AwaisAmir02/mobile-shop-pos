<?php

namespace Tests\Feature;

use App\Actions\ShipperAccess;
use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\CourierTool;
use App\Models\Consignment;
use App\Models\Role;
use App\Models\User;
use App\Support\PlanCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** A local courier can switch on the shipper login and the booking API; both are off until it does (owner, 2026-12-21). */
class LocalCourierShipperToolsTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourier();
    }

    private function turnOn(CourierTool ...$tools): void
    {
        foreach ($tools as $tool) {
            Volt::test('settings.modules')->call('toggleCourierTool', $tool->value)->assertHasNoErrors();
        }

        $this->shop = $this->shop->fresh();
        $this->actingAs($this->owner->fresh());
    }

    public function test_both_are_off_until_the_owner_turns_them_on_and_each_works_alone(): void
    {
        $this->assertSame([false, false], [$this->shop->fresh()->usesTool(CourierTool::ShipperPortal), $this->shop->fresh()->usesTool(CourierTool::ShipperApi)]);
        $this->get(route('customers.show', $this->shipper))->assertOk()->assertDontSee('data-shipper-access', false);
        Volt::test('settings.modules')->assertSee('data-optional-tool="shipper_portal"', false)->assertSee('data-optional-tool="shipper_api"', false);

        $this->turnOn(CourierTool::ShipperPortal);
        $this->assertSame([true, false], [$this->shop->usesTool(CourierTool::ShipperPortal), $this->shop->usesTool(CourierTool::ShipperApi)]);
        $this->get(route('customers.show', $this->shipper))->assertOk()->assertSee('data-shipper-access', false);
        // Its branches stay one shared list: nothing of a network comes with them.
        $this->assertFalse($this->shop->usesTool(CourierTool::Hubs));

        // Nothing else opens the same door.
        Volt::test('settings.modules')->call('toggleCourierTool', CourierTool::Franchises->value)->assertNotFound();
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Office', 'permissions' => ['settings']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]));
        Volt::test('settings.modules')->assertForbidden();
    }

    public function test_the_shipper_signs_in_and_books_by_api_and_both_stop_when_switched_off(): void
    {
        $this->turnOn(CourierTool::ShipperPortal, CourierTool::ShipperApi);
        $code = ShipperAccess::portalCode($this->shop);
        ShipperAccess::saveLogin($this->shipper, ['name' => 'Ali', 'login' => '0300 111 2222', 'password' => 'ali-parcels']);
        $key = ShipperAccess::createToken($this->shipper, 'Website');
        $parcel = ['reference' => 'A-1', 'receiver_name' => 'Ayesha', 'receiver_phone' => '03001234567', 'receiver_address' => 'House 12', 'city' => 'lahore', 'weight_kg' => 0.5, 'cod_amount' => 2500];
        Auth::guard('web')->logout();

        $this->post(route('shipper.sign-in', $code), ['login' => '03001112222', 'password' => 'ali-parcels'])->assertRedirect(route('shipper.parcels', $code));
        $this->withToken($key)->postJson('/api/courier/v1/parcels', ['parcels' => [$parcel]])->assertSuccessful();
        $booked = Consignment::withoutGlobalScopes()->sole();
        $this->get(route('shipper.parcels', $code))->assertOk()->assertSee($booked->tracking_number);

        $this->shop->forceFill(['shipper_portal_enabled' => false, 'shipper_api_enabled' => false])->save();
        $this->get(route('shipper.parcels', $code))->assertNotFound();
        $this->withToken($key)->postJson('/api/courier/v1/parcels', ['parcels' => [['reference' => 'A-2'] + $parcel]])->assertUnauthorized();
    }

    public function test_plans_list_them_for_every_courier_and_a_plan_without_them_keeps_them_off(): void
    {
        $rows = collect(PlanCatalogue::rowsFor(BusinessGroup::Courier))->keyBy('key');

        foreach (BusinessCategory::LocalCourier->optionalCourierTools() as $tool) {
            $this->assertNotContains($tool, BusinessCategory::LocalCourier->courierTools());
            $this->assertNotNull($row = $rows[PlanCatalogue::toolKey($tool)] ?? null);
            $this->assertSame([], $row->audience, 'Not marked as a network\'s only.');
        }

        $this->shop->forceFill(['feature_overrides' => ['tool:shipper_portal' => false]])->save();
        $this->actingAs($this->owner->fresh());
        Volt::test('settings.modules')->assertSee('Not on your plan')->call('toggleCourierTool', 'shipper_portal')->assertForbidden();
        // Switched on earlier, on another plan: still off.
        $this->shop->forceFill(['shipper_portal_enabled' => true])->save();
        $this->assertFalse($this->shop->fresh()->usesTool(CourierTool::ShipperPortal));
    }
}
