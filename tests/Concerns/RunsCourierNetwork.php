<?php

namespace Tests\Concerns;

use App\Actions\CourierAreas;
use App\Actions\ParcelDeliveries;
use App\Actions\RunSheets;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Role;
use App\Models\User;
use App\Support\BranchContext;

/** RunsCourier's courier as a network of three branches: Lahore (Main, head office), Multan and Karachi, each delivering in its own city. */
trait RunsCourierNetwork
{
    use RunsCourier;

    protected Branch $lahore;

    protected Branch $multan;

    protected Branch $karachi;

    protected function setUpNetwork(): void
    {
        $this->setUpCourier('courier_network');
        $this->lahore = Branch::where('is_main', true)->sole();
        $this->lahore->update(['name' => 'Lahore']);
        $this->multan = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Multan']);
        $this->karachi = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Karachi']);

        foreach (['Lahore' => $this->lahore, 'Multan' => $this->multan, 'Karachi' => $this->karachi] as $name => $branch) {
            $city = $this->city($name);
            CourierAreas::saveCity($this->shop->id, $name, $city->courier_zone_id, 'own', true, $city, $branch->id);
        }
    }

    protected function toMultan(array $data = []): Consignment
    {
        return $this->book($data + ['city_id' => $this->city('Multan')->id]);
    }

    /** Someone who works at one branch only. */
    protected function branchStaff(Branch $branch, array $permissions = ['parcels', 'parcel-dispatch', 'parcel-hubs', 'cod-cash', 'cash-balances']): User
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => $branch->name.' staff '.uniqid(), 'permissions' => $permissions]);

        return User::factory()->create(['shop_id' => $this->shop->id, 'branch_id' => $branch->id, 'role_id' => $role->id, 'is_owner' => false]);
    }

    /** The owner working in one branch, by the switcher. */
    protected function workingAt(?Branch $branch): void
    {
        BranchContext::current()->select($branch?->id);
    }

    protected function deliveredBy(CourierRider $rider, Consignment $parcel): Consignment
    {
        RunSheets::dispatch($rider, [$parcel->id], null);

        return ParcelDeliveries::deliver($parcel->fresh(), 'Someone', null, null, null, byRider: false);
    }
}
