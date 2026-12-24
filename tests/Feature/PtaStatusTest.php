<?php

namespace Tests\Feature;

use App\Actions\Buybacks;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\UpdateSale;
use App\Enums\PtaStatus;
use App\Models\Brand;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A phone's PTA status: recorded when it comes in (product form, Stock In's
 * quick add, buyback) and frozen on the sale line beside its IMEI, so the
 * bill keeps showing what was sold even if the product changes later.
 */
class PtaStatusTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Ali Mobiles']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        MainCategory::ensureDefaultsExist($this->shop->id);
        Brand::create(['shop_id' => $this->shop->id, 'name' => 'Samsung']);
    }

    protected function phone(?PtaStatus $pta, string $imei = '356938035643809'): Product
    {
        $product = Product::create([
            'shop_id' => $this->shop->id, 'type' => 'mobile', 'name' => 'Galaxy A15', 'price' => 45000, 'stock_quantity' => 0,
            'details' => ['brand' => 'Samsung', 'model' => 'A15', 'imei' => $imei, 'category' => null] + ($pta ? ['pta' => $pta->value] : []),
        ]);
        CreateStockIn::handle([['product_id' => $product->id, 'quantity' => 1, 'cost_price' => 40000, 'selling_price' => 45000]], null, 'paid', null, now()->toDateString(), null, $this->owner->id);

        return $product->fresh();
    }

    public function test_the_product_form_records_it_and_reads_it_back(): void
    {
        Livewire::test('products.index')
            ->set('type', 'mobile')
            ->set('name', 'Galaxy A15')
            ->set('brand', 'Samsung')
            ->set('imei', '356938035643809')
            ->set('pta', 'non_pta')
            ->set('price', '45000')
            ->set('stock_quantity', '1')
            ->call('save')
            ->assertHasNoErrors();

        $product = Product::where('name', 'Galaxy A15')->firstOrFail();
        $this->assertSame(PtaStatus::NonPta, $product->ptaStatus());
        $this->assertStringContainsString('Non-PTA', $product->summaryLine());

        Livewire::test('products.index')->call('openEdit', $product->id)->assertSet('pta', 'non_pta');
    }

    public function test_stock_ins_quick_add_records_it(): void
    {
        Livewire::test('products.quick-create')
            ->set('type', 'mobile')
            ->set('name', 'Redmi 13')
            ->set('brand', 'Samsung')
            ->set('pta', 'pta')
            ->set('price', '38000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(PtaStatus::Approved, Product::where('name', 'Redmi 13')->firstOrFail()->ptaStatus());
    }

    public function test_a_wrong_value_is_refused(): void
    {
        Livewire::test('products.quick-create')
            ->set('type', 'mobile')->set('name', 'X')->set('brand', 'Samsung')->set('pta', 'maybe')->set('price', '1')
            ->call('save')
            ->assertHasErrors('pta');
    }

    public function test_the_sale_line_keeps_it_and_the_bill_shows_it(): void
    {
        $phone = $this->phone(PtaStatus::Approved);
        $sale = CreateSale::handle([['product_id' => $phone->id, 'quantity' => 1, 'discount' => 0, 'custom_price' => null]], 0, null, $this->owner->id, now()->toDateString(), 45000);
        $item = $sale->items()->firstOrFail();

        $this->assertSame(PtaStatus::Approved, $item->pta_status);

        // Changing the product later leaves the sold line as it was, an edit of the sale too.
        $phone->update(['details' => array_merge($phone->details, ['pta' => PtaStatus::NonPta->value])]);
        UpdateSale::handle($sale, [[
            'product_id' => $phone->id, 'product_name' => 'Galaxy A15', 'product_type' => 'mobile', 'quantity' => 1, 'discount' => 0, 'custom_price' => null,
        ]], 0, null, $this->owner->id, now()->toDateString());
        $this->assertSame(PtaStatus::Approved, $sale->fresh()->items()->firstOrFail()->pta_status);

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('PTA approved')->assertSee('data-item-pta', false);
    }

    public function test_a_phone_without_it_sells_as_before(): void
    {
        $phone = $this->phone(null);
        $sale = CreateSale::handle([['product_id' => $phone->id, 'quantity' => 1, 'discount' => 0, 'custom_price' => null]], 0, null, $this->owner->id, now()->toDateString(), 45000);

        $this->assertNull($sale->items()->firstOrFail()->pta_status);
        $this->assertArrayNotHasKey('pta', $phone->details);
        $this->get(route('sales.show', $sale))->assertOk()->assertDontSee('data-item-pta', false);
    }

    public function test_a_buyback_carries_its_pta_tick_to_the_product(): void
    {
        $buyback = Buybacks::record($this->shop, [
            'seller_name' => 'Bilal', 'brand' => 'Samsung', 'model' => 'A05', 'imei' => '490154203237518', 'condition' => 'good',
            'pta_approved' => false, 'price' => 15000, 'selling_price' => 19000, 'bought_on' => now()->toDateString(),
        ], $this->owner->id, 'cash', null);

        $this->assertSame(PtaStatus::NonPta, $buyback->product->fresh()->ptaStatus());
    }
}
