<?php

namespace Tests\Concerns;

use App\Actions\CreateStockIn;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BusinessCategories;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * A company (Company group tests): the owner signed in; one vendor; raw
 * materials in stock (steel sheet 100 kg at Rs 300/kg, paint 20 litre at Rs
 * 1,500/litre, cartons 50 at Rs 80); a finished product with no stock (Steel
 * almirah, sells at Rs 25,000); and a business client, Hamza Traders, with
 * an NTN and STRN. Today is 10 Dec 2026.
 */
trait CompanyFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected Vendor $vendor;

    protected Product $steel;

    protected Product $paint;

    protected Product $carton;

    protected Product $almirah;

    protected Customer $client;

    protected function openCompany(string $category = 'manufacturer', array $attributes = []): void
    {
        Carbon::setTestNow('2026-12-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Lahore Steel '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->shop->refresh();
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);

        $this->vendor = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Ittefaq Steel']);
        $this->steel = $this->material('Steel sheet', 'kg', 300);
        $this->paint = $this->material('Paint', 'litre', 1500);
        $this->carton = $this->material('Carton', 'piece', 80, 'Packing');
        CreateStockIn::handle([
            ['product_id' => $this->steel->id, 'quantity' => 100, 'cost_price' => 300, 'selling_price' => 0],
            ['product_id' => $this->paint->id, 'quantity' => 20, 'cost_price' => 1500, 'selling_price' => 0],
            ['product_id' => $this->carton->id, 'quantity' => 50, 'cost_price' => 80, 'selling_price' => 0],
        ], $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
        foreach ([$this->steel, $this->paint, $this->carton] as $product) {
            $product->refresh();
        }

        $this->almirah = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Steel almirah', 'unit' => 'piece', 'price' => 25000, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Finished goods']]);

        $this->client = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Hamza Ali', 'business_name' => 'Hamza Traders', 'ntn' => '1234567-8', 'strn' => '3277876123456']);
    }

    protected function material(string $name, string $unit, float $cost, string $category = 'Raw material'): Product
    {
        return Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => $name, 'unit' => $unit, 'price' => 0, 'cost_price' => $cost, 'stock_quantity' => 0, 'details' => ['category' => $category]]);
    }
}
