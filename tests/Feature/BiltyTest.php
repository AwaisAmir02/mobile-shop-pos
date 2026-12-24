<?php

namespace Tests\Feature;

use App\Enums\WholesaleTool;
use App\Models\Sale;
use App\Models\SaleDispatch;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\DistributionFixtures;
use Tests\TestCase;

/**
 * The goods transport a wholesale sale went with (WholesaleTool::Bilty): the
 * transporter, bilty number and date, vehicle and packages, recorded on the
 * sale page and printed on the invoice.
 */
class BiltyTest extends TestCase
{
    use DistributionFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->useShop('wholesaler');
        $this->stock(50);
    }

    public function test_wholesalers_and_traders_have_it_and_distributors_and_shops_dont(): void
    {
        foreach (['wholesaler' => true, 'trader' => true, 'trading_company' => true, 'distributor' => false, 'clothing' => false] as $category => $has) {
            $this->assertSame($has, Shop::create(['name' => $category, 'business_category' => $category])->usesTool(WholesaleTool::Bilty), $category);
        }
    }

    public function test_the_bilty_is_recorded_on_the_sale_page_and_printed_on_the_invoice(): void
    {
        $sale = $this->sell($this->customer(), 5, 0);

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('Add bilty');

        Livewire::test('sales.transport', ['saleId' => $sale->id])
            ->call('edit')
            ->call('save')
            ->assertHasErrors('transporter')
            ->set('transporter', 'Daewoo Cargo')
            ->set('biltyNo', 'DC-77812')
            ->set('biltyDate', '2026-11-20')
            ->set('vehicleNo', 'lea 4512')
            ->set('packages', '1.5')
            ->call('save')
            ->assertHasErrors('packages')
            ->set('packages', '6')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Daewoo Cargo');

        $dispatch = SaleDispatch::sole();
        $this->assertSame(['Daewoo Cargo', 'DC-77812', 'LEA 4512', 6], [$dispatch->transporter, $dispatch->bilty_no, $dispatch->vehicle_no, $dispatch->packages]);
        $this->assertSame('Daewoo Cargo · Bilty DC-77812 (20 Nov 2026) · LEA 4512 · 6 packages', $dispatch->summary());

        $html = view('pdf.invoice', ['sale' => Sale::findOrFail($sale->id)])->render();
        $this->assertStringContainsString('Sent by', $html);
        $this->assertStringContainsString('DC-77812', $html);

        // Corrected in place, then cleared.
        Livewire::test('sales.transport', ['saleId' => $sale->id])->call('edit')->set('transporter', 'TCS Cargo')->call('save')->assertHasNoErrors();
        $this->assertSame('TCS Cargo', SaleDispatch::sole()->transporter);
        Livewire::test('sales.transport', ['saleId' => $sale->id])->call('clear');
        $this->assertSame(0, SaleDispatch::count());
        $this->assertStringNotContainsString('Sent by', view('pdf.invoice', ['sale' => Sale::findOrFail($sale->id)])->render());
    }

    public function test_a_trade_without_the_tool_sees_nothing_and_cant_save(): void
    {
        $this->useShop('distributor');
        $this->stock(10);
        $sale = $this->sell($this->customer(), 1, 0);

        $this->get(route('sales.show', $sale))->assertOk()->assertDontSee('Add bilty');
        Livewire::test('sales.transport', ['saleId' => $sale->id])->set('transporter', 'Daewoo Cargo')->call('save')->assertForbidden();
        $this->assertSame(0, SaleDispatch::count());
    }

    public function test_a_salesperson_without_sales_access_cant_save(): void
    {
        $sale = $this->sell($this->customer(), 1, 0);
        $clerk = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => null]);

        Livewire::actingAs($clerk)->test('sales.transport', ['saleId' => $sale->id])->set('transporter', 'X')->call('save')->assertForbidden();
        $this->assertSame(0, SaleDispatch::count());
    }
}
