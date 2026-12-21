<?php

namespace Tests\Concerns;

use App\Actions\Consignments;
use App\Actions\CourierRiders;
use App\Actions\RateCards;
use App\Actions\ShipperAccounts;
use App\Enums\CityDelivery;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\CourierRider;
use App\Models\CourierZone;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;

/**
 * A local courier in Lahore with one rate card. Within the city: 150 up to
 * half a kilo, 200 up to one, +100 a further kilo; elsewhere 250 / 300 /
 * +150. Fuel 10%, COD fee 1% (at least 20), returns at half.
 */
trait RunsCourier
{
    protected Shop $shop;

    protected User $owner;

    protected RateCard $card;

    protected Customer $shipper;

    protected function setUpCourier(string $type = 'local_courier'): void
    {
        $this->shop = Shop::create(['name' => 'City Riders', 'business_category' => $type]);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);

        $within = CourierZone::where('name', 'Within city')->sole();
        $this->city()->update(['courier_zone_id' => $within->id, 'delivery' => CityDelivery::Own]);
        $this->card = RateCards::save($this->shop->id, ['name' => 'Standard', 'fuel_percent' => 10, 'cod_fee_percent' => 1, 'cod_fee_minimum' => 20, 'return_percent' => 50], [
            $within->id => ['half_kg' => 150, 'one_kg' => 200, 'extra_kg' => 100],
            CourierZone::where('name', 'Other cities')->sole()->id => ['half_kg' => 250, 'one_kg' => 300, 'extra_kg' => 150],
        ]);
        $this->shipper = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ali', 'business_name' => 'Ali Traders', 'phone' => '03001112222']);
    }

    protected function city(string $name = 'Lahore'): CourierCity
    {
        return CourierCity::where('name', $name)->sole();
    }

    protected function terms(array $data, ?Customer $shipper = null): void
    {
        ShipperAccounts::save($shipper ?? $this->shipper, $data + ['billing' => 'cod']);
    }

    /** @return array<string, mixed> */
    protected function parcelData(array $data = []): array
    {
        return $data + [
            'customer_id' => $this->shipper->id, 'receiver_name' => 'Ayesha Khan', 'receiver_phone' => '0300 1234567', 'receiver_address' => 'House 12, Gulberg',
            'city_id' => $this->city()->id, 'weight_kg' => '0.5', 'cod_amount' => '3000',
        ];
    }

    /** @return array<string, mixed> a parcel from someone with no account */
    protected function walkInData(array $data = []): array
    {
        return $this->parcelData($data + ['customer_id' => null, 'sender_name' => 'Bilal', 'cod_amount' => '']);
    }

    protected function rider(string $name, array $data = []): CourierRider
    {
        return CourierRiders::save($this->shop, $data + ['name' => $name, 'login' => CourierRiders::LOGIN_NONE]);
    }

    /** @return array{0: CourierRider, 1: User} */
    protected function riderWithLogin(string $name = 'Kashif'): array
    {
        $rider = $this->rider($name, ['login' => CourierRiders::LOGIN_OWN, 'login_name' => strtolower($name).'@example.com', 'password' => 'Rider-pass-77']);

        return [$rider, $rider->user];
    }

    protected function book(array $data = [], array $payment = ['cash', null]): Consignment
    {
        return Consignments::book($this->shop->fresh(), $this->parcelData($data), $this->owner->id, $payment);
    }
}
