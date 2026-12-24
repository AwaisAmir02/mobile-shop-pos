<?php

namespace Tests\Feature;

use App\Actions\SaleReturns;
use App\Enums\ShipmentStatus;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\ParcelRefusals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\OnlineShopFixtures;
use Tests\TestCase;

/**
 * A buyer's number that refused parcels or sent delivered orders back is
 * flagged on the order lists and the register. Worked out from what's already
 * recorded: nothing is stored and nothing is shared between shops.
 */
class RiskyCustomerFlagTest extends TestCase
{
    use OnlineShopFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openOnlineShop();
    }

    protected function returned(Sale $sale): void
    {
        SaleReturns::create($sale->fresh(), ['p'.$this->suit->id => ['quantity' => '1']], 'cash', null, 'Wrong size', $this->owner->id, byOwner: true);
    }

    public function test_returns_count_once_per_order_beside_refusals(): void
    {
        $this->parcel($this->codSale(1, 250), ShipmentStatus::Returned);
        $delivered = $this->codSale(2, 250, '+92 321 4445556');
        $this->parcel($delivered, ShipmentStatus::Delivered);
        $this->returned($delivered);
        $this->returned($delivered);

        $flag = ParcelRefusals::forPhone($this->shop->id, '0321-4445556');
        $this->assertSame([1, 1], [$flag['count'], $flag['returns']]);
        // The order being looked at doesn't count against itself.
        $this->assertSame(0, ParcelRefusals::forPhone($this->shop->id, '03214445556', $delivered->id)['returns']);

        $flags = ParcelRefusals::forPhones($this->shop->id, ['0321 4445556', '0300 0000000', null]);
        $this->assertSame(['count' => 1, 'returns' => 1], array_intersect_key(ParcelRefusals::flagFor($flags, '923214445556'), ['count' => 0, 'returns' => 0]));
        $this->assertNull(ParcelRefusals::flagFor($flags, '0300 0000000'));

        $other = Shop::create(['name' => 'Other', 'business_category' => 'social_seller']);
        $this->assertSame([0, 0], array_values(array_intersect_key(ParcelRefusals::forPhone($other->id, '03214445556'), ['count' => 0, 'returns' => 0])));
    }

    public function test_the_order_screens_and_register_show_the_flag(): void
    {
        $delivered = $this->codSale(1, 250);
        $this->parcel($delivered, ShipmentStatus::Delivered);
        $this->returned($delivered);

        Livewire::test('sales.create')
            ->set('delivery.phone', '0321 4445556')
            ->assertSee('Returned 1 order before')
            ->set('delivery.phone', '0300 7654321')
            ->assertDontSee('Returned 1 order before');

        $this->parcel($this->codSale(1, 250), ShipmentStatus::Returned);
        Livewire::test('sales.create')
            ->set('delivery.phone', '0321 4445556')
            ->assertSee('Refused 1 time before')
            ->assertSee('1 delivered order also came back as returns.');

        $this->get(route('sales.show', $this->codSale()))->assertOk()->assertSee('Risky: refused 1 parcel, returned 1 order');
    }
}
