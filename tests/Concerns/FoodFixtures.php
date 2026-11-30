<?php

namespace Tests\Concerns;

use App\Actions\CreateStockIn;
use App\Actions\FoodSetup;
use App\Actions\MenuItems;
use App\Actions\ModifierGroups;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BusinessCategories;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * A restaurant (Food group tests): the owner signed in; ingredients in stock
 * from one vendor (chicken 10 kg at Rs 800/kg, buns 100 at Rs 20, cheese
 * 2 kg at Rs 2,000/kg) and a cold drink sold as it is (24 at Rs 60, sells at
 * Rs 100); a Grill station; tables T1 and T2; waiter Bilal and rider Asif;
 * a Meezan account. Menu: Zinger burger Rs 600 (0.15 kg chicken + 1 bun),
 * with a "Size" group (Regular +0, Large +200) and "Extras" (Extra cheese
 * +100, takes 0.05 kg cheese); Fries Rs 250 (no recipe); Deal 1 Rs 1,000 =
 * 2 Zingers. Today is 10 Nov 2026.
 */
trait FoodFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected Product $chicken;

    protected Product $bun;

    protected Product $cheese;

    protected Product $drink;

    protected MenuItem $zinger;

    protected MenuItem $fries;

    protected MenuItem $deal;

    protected ModifierGroup $size;

    protected ModifierGroup $extras;

    protected DiningTable $t1;

    protected DiningTable $t2;

    protected Employee $bilal;

    protected Employee $asif;

    protected ShopAccount $meezan;

    protected function openRestaurant(string $category = 'restaurant', array $attributes = []): void
    {
        Carbon::setTestNow('2026-11-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Karachi Grill '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->shop->refresh();
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);

        $vendor = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Metro']);
        $this->chicken = $this->stocked('Chicken', 'kg', 10, 800, 0);
        $this->bun = $this->stocked('Burger bun', 'piece', 100, 20, 0);
        $this->cheese = $this->stocked('Cheese', 'kg', 2, 2000, 0);
        $this->drink = $this->stocked('Cold drink', 'piece', 24, 60, 100);
        CreateStockIn::handle([
            ['product_id' => $this->chicken->id, 'quantity' => 10, 'cost_price' => 800, 'selling_price' => 0],
            ['product_id' => $this->bun->id, 'quantity' => 100, 'cost_price' => 20, 'selling_price' => 0],
            ['product_id' => $this->cheese->id, 'quantity' => 2, 'cost_price' => 2000, 'selling_price' => 0],
            ['product_id' => $this->drink->id, 'quantity' => 24, 'cost_price' => 60, 'selling_price' => 100],
        ], $vendor->id, 'paid', null, '2026-11-01', null, $this->owner->id);
        foreach ([$this->chicken, $this->bun, $this->cheese, $this->drink] as $product) {
            $product->refresh();
        }

        $grill = FoodSetup::saveStation($this->shop->id, 'Grill');
        $burgers = MenuCategory::create(['shop_id' => $this->shop->id, 'name' => 'Burgers', 'kitchen_station_id' => $grill->id]);
        $this->t1 = FoodSetup::saveTable($this->shop->id, ['name' => 'T1', 'seats' => 4]);
        $this->t2 = FoodSetup::saveTable($this->shop->id, ['name' => 'T2', 'seats' => 2]);
        $this->bilal = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'designation' => 'Waiter', 'rate' => 30000, 'joined_on' => '2026-01-01']);
        $this->asif = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Asif', 'designation' => 'Rider', 'rate' => 25000, 'joined_on' => '2026-01-01']);
        $this->meezan = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'Bank']);

        $this->size = ModifierGroups::save($this->shop->id, 'Size', 1, 1, [['name' => 'Regular', 'price' => 0], ['name' => 'Large', 'price' => 200]]);
        $this->extras = ModifierGroups::save($this->shop->id, 'Extras', 0, 3, [['name' => 'Extra cheese', 'price' => 100, 'recipe' => [['product_id' => $this->cheese->id, 'quantity' => 0.05]]]]);

        $this->zinger = MenuItems::save($this->shop->id, [
            'name' => 'Zinger burger', 'price' => 600, 'menu_category_id' => $burgers->id,
            'modifier_group_ids' => [$this->size->id, $this->extras->id],
            'recipe' => [['product_id' => $this->chicken->id, 'quantity' => 0.15], ['product_id' => $this->bun->id, 'quantity' => 1]],
        ]);
        $this->fries = MenuItems::save($this->shop->id, ['name' => 'Fries', 'price' => 250, 'menu_category_id' => $burgers->id]);
        $this->deal = MenuItems::save($this->shop->id, ['name' => 'Deal 1', 'price' => 1000, 'is_deal' => true, 'deal_items' => [['menu_item_id' => $this->zinger->id, 'quantity' => 2]]]);
    }

    protected function stocked(string $name, string $unit, int|float $quantity, float $cost, float $price): Product
    {
        return Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => $name, 'unit' => $unit, 'price' => $price, 'cost_price' => $cost, 'stock_quantity' => 0, 'details' => ['category' => 'Ingredients']]);
    }

    /** The option ids of the named choices. */
    protected function optionIds(string ...$names): array
    {
        return \App\Models\ModifierOption::whereIn('name', $names)->pluck('id')->all();
    }

    protected function regular(): int
    {
        return $this->optionIds('Regular')[0];
    }
}
