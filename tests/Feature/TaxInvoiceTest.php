<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CreateSale;
use App\Actions\SalesTaxSettings;
use App\Actions\TaxInvoices;
use App\Enums\Province;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\ReportQueries\SalesTaxRegister;
use App\Services\InvoicePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Data a sales tax return and a digital invoice need: the shop's own unbroken
 * tax invoice numbers, each line's share of the tax, HS codes, provinces and
 * the register that lists them. Nothing is sent to FBR or a province.
 */
class TaxInvoiceTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Product $chair;

    protected Product $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('trading_company');
        $this->chair = $this->product('Office chair', 10000, '9401.3000');
        $this->desk = $this->product('Desk', 7333.33, null);
        \App\Actions\CreateStockIn::handle([
            ['product_id' => $this->chair->id, 'quantity' => 20, 'cost_price' => 6000, 'selling_price' => 10000],
            ['product_id' => $this->desk->id, 'quantity' => 20, 'cost_price' => 4000, 'selling_price' => 7333.33],
        ], $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18, 'inclusive' => false], '1234567-8', '3277876100000', Province::Punjab->value);
        $this->shop->refresh();
    }

    protected function product(string $name, float $price, ?string $hs): Product
    {
        return Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => $name, 'unit' => 'piece', 'price' => $price, 'cost_price' => 1,
            'stock_quantity' => 0, 'hs_code' => $hs, 'details' => ['category' => 'Finished goods']]);
    }

    protected function sell(array $lines, float $discount = 0, bool $tax = true, ?int $customerId = null): Sale
    {
        return CreateSale::handle(lines: array_map(fn ($l) => $l + ['discount' => 0], $lines), invoiceDiscount: $discount, customerId: $customerId ?? $this->client->id,
            userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 0, paymentMethod: null, salesTax: $tax);
    }

    public function test_taxed_bills_get_the_shops_own_unbroken_numbers_and_a_cancelled_one_keeps_its_number(): void
    {
        $first = $this->sell([['product_id' => $this->chair->id, 'quantity' => 1]]);
        $untaxed = $this->sell([['product_id' => $this->chair->id, 'quantity' => 1]], tax: false);
        $second = $this->sell([['product_id' => $this->desk->id, 'quantity' => 1]]);

        $this->assertSame([1, null, 2], [$first->fresh()->tax_invoice_no, $untaxed->fresh()->tax_invoice_no, $second->fresh()->tax_invoice_no]);
        $this->assertSame('STI-000002', TaxInvoices::number($second->fresh()));

        CancelSale::handle($second->fresh(), $this->owner->id, 'Wrong buyer');
        $third = $this->sell([['product_id' => $this->desk->id, 'quantity' => 1]]);
        $this->assertSame(3, $third->fresh()->tax_invoice_no, 'A cancelled invoice keeps its number; the next one moves on');

        $other = Shop::create(['name' => 'Other', 'business_category' => 'trading_company', 'sales_tax_enabled' => true, 'sales_tax_rate' => 18]);
        $this->assertNull(Sale::withoutGlobalScopes()->where('shop_id', $other->id)->max('tax_invoice_no'), 'Each shop counts on its own');
    }

    public function test_each_line_gets_its_share_of_the_tax_and_the_lines_add_up_to_the_bill(): void
    {
        // 10,000 + 3 x 7,333.33 = 31,999.99, less 1,000.01 = 30,999.98; 18% = 5,579.9964 -> 5,580.00.
        $sale = $this->sell([['product_id' => $this->chair->id, 'quantity' => 1], ['product_id' => $this->desk->id, 'quantity' => 3]], 1000.01)->fresh('items');

        $this->assertSame(round((float) $sale->tax_amount, 2), round($sale->items->sum(fn ($i) => (float) $i->tax_amount), 2));
        $this->assertSame(30999.98, round($sale->items->sum(fn ($i) => (float) $i->taxable_value), 2));
        $chair = $sale->items->firstWhere('product_id', $this->chair->id);
        $this->assertEqualsWithDelta(10000 - 1000.01 * 10000 / 31999.99, (float) $chair->taxable_value, 0.01);
    }

    public function test_inclusive_prices_split_each_line_into_value_and_tax(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18, 'inclusive' => true], '1234567-8', '3277876100000', Province::Sindh->value);
        $sale = $this->sell([['product_id' => $this->chair->id, 'quantity' => 1], ['product_id' => $this->desk->id, 'quantity' => 1]])->fresh('items');

        foreach ($sale->items as $item) {
            $this->assertEqualsWithDelta((float) $item->line_total, (float) $item->taxable_value + (float) $item->tax_amount, 0.001);
        }

        $this->assertSame(Province::Sindh, $this->shop->fresh()->province);
    }

    public function test_the_invoice_shows_the_tax_number_line_shares_hs_code_and_no_qr_without_an_authority_number(): void
    {
        $this->client->update(['province' => Province::Sindh->value]);
        $sale = $this->sell([['product_id' => $this->chair->id, 'quantity' => 2]]);

        $html = view('pdf.invoice', app(InvoicePdfService::class)->viewData($sale->fresh()))->render();
        foreach (['STI-000001', '9401.3000', 'Sindh', '3,600.00'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('data-fiscal-qr', $html);

        $sale->forceFill(['fiscal_invoice_no' => '123456ABCD7890', 'fiscal_authority' => 'fbr'])->save();
        $this->assertStringContainsString('data-fiscal-qr', view('pdf.invoice', app(InvoicePdfService::class)->viewData($sale->fresh()))->render());

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('STI-000001');
    }

    public function test_the_register_lists_every_line_by_tax_invoice_including_cancelled_ones(): void
    {
        $kept = $this->sell([['product_id' => $this->chair->id, 'quantity' => 1], ['product_id' => $this->desk->id, 'quantity' => 1]]);
        $cancelled = $this->sell([['product_id' => $this->desk->id, 'quantity' => 1]]);
        CancelSale::handle($cancelled->fresh(), $this->owner->id, 'Mistake');
        $this->sell([['product_id' => $this->desk->id, 'quantity' => 1]], tax: false);

        $register = new SalesTaxRegister('2026-12-01', '2026-12-31');
        $this->assertCount(3, $register->rows());
        $this->assertSame(['invoices' => 1, 'value' => 17333.33, 'tax' => (float) $kept->fresh()->tax_amount, 'cancelled' => 1], $register->totals());
        $rows = $register->tableRows(false);
        $this->assertSame(['STI-000001', '9401.3000', 'Issued'], [$rows[0][0], $rows[0][7], $rows[0][13]]);
        $this->assertSame('Cancelled', $rows[2][13]);
        $this->assertSame('1234567-8', $rows[0][4]);

        Volt::test('reports.sales-tax')->assertOk()->assertSee('STI-000002')->assertSee('1 cancelled, not counted');
        $this->get(route('reports.sales-tax'))->assertOk();

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Cashier', 'permissions' => ['sales']]);
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->actingAs($cashier)->get(route('reports.sales-tax'))->assertForbidden();
    }

    public function test_hs_codes_and_provinces_are_checked(): void
    {
        $page = Volt::test('products.index')->call('openEdit', $this->desk->id);
        $page->set('hs_code', '94')->call('save')->assertHasErrors('hs_code');
        $page->set('hs_code', '9403.6000')->call('save')->assertHasNoErrors('hs_code');

        try {
            SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18], null, null, 'mars');
            $this->fail('An unknown province should be refused.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertSame(Province::Punjab, $this->shop->fresh()->province);
        }
    }
}
