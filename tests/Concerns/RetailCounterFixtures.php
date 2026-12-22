<?php

namespace Tests\Concerns;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;

/** A clothing shop with stock, its owner, a cashier and a customer: shifts and loyalty run on it. */
trait RetailCounterFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected User $cashier;

    protected Customer $customer;

    protected Product $kurta;

    protected function openRetailShop(array $shop = []): void
    {
        // Midday: from 12 to 5 am in Pakistan the shop's date is a day ahead of now(), which is UTC.
        $this->travelTo(now()->setTime(7, 0));

        $this->shop = Shop::create(['name' => 'Libas', 'business_category' => 'clothing'] + $shop);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'permissions' => ['sales']]);
        $this->cashier = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]);
        $this->customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001234567']);
        $this->actingAs($this->owner);

        $this->kurta = Product::create([
            'shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Lawn Kurta', 'price' => 2000, 'stock_quantity' => 0, 'details' => ['category' => null],
        ]);
        CreateStockIn::handle(
            [['product_id' => $this->kurta->id, 'quantity' => 50, 'cost_price' => 1000, 'selling_price' => 2000]],
            null, 'paid', null, '2026-10-01', null, $this->owner->id,
        );
    }

    protected function sellKurtas(User $by, int $quantity, float $paid, ?int $customerId = null, string $method = 'cash', int $points = 0, float $credit = 0.0, ?int $accountId = null): Sale
    {
        return CreateSale::handle(
            lines: [['product_id' => $this->kurta->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]],
            invoiceDiscount: 0.0,
            customerId: $customerId,
            userId: $by->id,
            saleDate: now()->toDateString(),
            amountPaid: $paid,
            paymentMethod: $method,
            shopAccountId: $accountId,
            storeCredit: $credit,
            loyaltyPoints: $points,
        );
    }
}
