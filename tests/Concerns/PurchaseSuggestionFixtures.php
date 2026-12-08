<?php

namespace Tests\Concerns;

use App\Actions\CreateStockIn;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Models\Vendor;
use App\Services\BusinessCategories;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

/** A shop of any sub-type with its owner signed in, products bought in from vendors through Stock In. */
trait PurchaseSuggestionFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected function openShop(string $category, array $attributes = []): void
    {
        // Midday UTC: the shop's day (Karachi) and the server's day agree.
        Carbon::setTestNow('2026-11-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Suggestions test '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->shop->refresh();
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);
    }

    protected function supplier(string $name): Vendor
    {
        return Vendor::create(['shop_id' => $this->shop->id, 'name' => $name]);
    }

    /** A product with no stock yet, then $quantity bought from $vendor (or with no vendor) at $cost. */
    protected function bought(string $name, int|float $quantity, ?Vendor $vendor = null, float $cost = 100, array $attributes = []): Product
    {
        $product = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => $name, 'price' => $cost * 1.2, 'cost_price' => $cost, 'stock_quantity' => 0, 'details' => ['category' => 'Stock']] + $attributes);

        if ($quantity > 0) {
            CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => $cost * 1.2]], $vendor?->id, 'paid', null, '2026-11-01', null, $this->owner->id);
        }

        return $product->fresh();
    }

    /** @return array<int, \App\Support\PurchaseSuggestion> keyed by product id */
    protected function suggestions(): array
    {
        return \App\Actions\PurchaseSuggestions::for($this->shop->fresh())->keyBy(fn ($row) => $row->product->id)->all();
    }
}
