<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\ForeignPayments;
use App\Actions\Quotations;
use App\Actions\SalesTaxSettings;
use App\Enums\Currency;
use App\Enums\QuotationKind;
use App\Enums\QuotationStatus;
use App\Enums\SaleLineKind;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Quotations and proforma invoices (Company group P1): saved with product
 * lines and typed lines, printed with the shop's sales tax, and turned into
 * a sale, a sales order or (an agency's) a project; declined, cancelled,
 * and reopened when the sale they became is cancelled. One priced in a
 * foreign currency keeps it, without sales tax.
 */
class QuotationsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        // 10 almirahs in stock.
        \App\Actions\CreateStockIn::handle([['product_id' => $this->almirah->id, 'quantity' => 10, 'cost_price' => 15000, 'selling_price' => 25000]], $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
    }

    /** 2 almirahs at 24,000 less 1,000 on the line, plus delivery and fitting 5,000: 52,000. */
    protected function quote(float $discount = 0, QuotationKind $kind = QuotationKind::Quotation, ?array $lines = null): Quotation
    {
        return Quotations::save(null, $this->shop->id, $this->client->id, $kind, '2026-12-10', '2026-12-31', $lines ?? [
            ['product_id' => $this->almirah->id, 'quantity' => 2, 'unit_price' => 24000, 'discount' => 1000],
            ['product_id' => '', 'description' => 'Delivery and fitting', 'quantity' => 1, 'unit_price' => 5000],
            ['product_id' => '', 'description' => '', 'quantity' => '', 'unit_price' => ''],
        ], $discount, null, 'Valid for 3 weeks. 50% advance.', $this->owner->id);
    }

    public function test_a_quotation_is_numbered_and_priced_line_by_line(): void
    {
        $quotation = $this->quote();
        $proforma = $this->quote(0, QuotationKind::Proforma);

        $this->assertSame(['QT-0001', 'PI-0002'], [$quotation->reference(), $proforma->reference()]);
        $this->assertSame([2, 52000.0, QuotationStatus::Open], [$quotation->lines->count(), $quotation->netTotal(), $quotation->status]);
        $this->assertSame(['Steel almirah', 'Delivery and fitting'], $quotation->lines->pluck('description')->all());
    }

    public function test_bad_lines_are_refused(): void
    {
        foreach ([
            'lines' => [['product_id' => '', 'description' => '', 'quantity' => '', 'unit_price' => '']],
            'lines.0.quantity' => [['product_id' => '', 'description' => 'Design', 'quantity' => 1.5, 'unit_price' => 100]],
            'lines.0.unit_price' => [['product_id' => $this->almirah->id, 'quantity' => 1, 'unit_price' => '']],
            'lines.0.discount' => [['product_id' => $this->almirah->id, 'quantity' => 1, 'unit_price' => 100, 'discount' => 101]],
        ] as $key => $lines) {
            try {
                $this->quote(0, QuotationKind::Quotation, $lines);
                $this->fail("Should refuse with $key");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $this->expectException(ValidationException::class);
        $this->quote(60000);
    }

    public function test_the_printed_quotation_carries_the_tax_and_both_tax_numbers(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18], '1234567-8', null);
        $quotation = $this->quote();

        $this->assertSame([9360.0, 61360.0], [Quotations::totals($quotation)['tax_amount'], Quotations::totals($quotation)['total']]);

        $html = view('pdf.quotation', ['quotation' => $quotation->load(['lines', 'customer', 'shop']), 'shop' => $this->shop->fresh(), 'totals' => Quotations::totals($quotation)])->render();
        foreach (['Quotation', 'QT-0001', 'NTN 1234567-8', 'Hamza Traders', '3277876123456', 'Delivery and fitting', 'Sales tax 18%', '61,360.00', 'Valid for 3 weeks'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $this->get(route('quotations.pdf', $quotation))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_accepted_it_becomes_a_sale_with_tax_and_the_stock_goes(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18], null, null);
        $sale = Quotations::toSale($this->quote(2000), 20000, 'cash', null, $this->owner->id);

        // 52,000 less 2,000 = 50,000, + 18% = 59,000.
        $this->assertSame([50000.0, 9000.0, 59000.0, 39000.0], [(float) $sale->subtotal - (float) $sale->discount_amount, (float) $sale->tax_amount, (float) $sale->total, $sale->amountDue()]);
        $this->assertSame(8.0, (float) $this->almirah->fresh()->stock_quantity);
        $custom = $sale->items->firstWhere('line_kind', SaleLineKind::Custom);
        $this->assertSame(['Delivery and fitting', 5000.0], [$custom->product_name, (float) $custom->line_total]);

        $quotation = Quotation::sole();
        $this->assertSame([QuotationStatus::Accepted, $sale->id], [$quotation->status, $quotation->sale_id]);

        // Cancelling the bill reopens the quotation.
        CancelSale::handle($sale, $this->owner->id, 'Wrong customer');
        $this->assertSame([QuotationStatus::Open, null], [$quotation->fresh()->status, $quotation->fresh()->sale_id]);
        $this->assertSame(10.0, (float) $this->almirah->fresh()->stock_quantity);
    }

    public function test_short_stock_stops_the_sale_and_leaves_the_quotation_open(): void
    {
        $quotation = $this->quote(0, QuotationKind::Quotation, [['product_id' => $this->almirah->id, 'quantity' => 11, 'unit_price' => 24000]]);

        try {
            Quotations::toSale($quotation, 0, null, null, $this->owner->id);
            $this->fail('Should be short of stock.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('convert', $e->errors());
        }

        $this->assertSame(QuotationStatus::Open, $quotation->fresh()->status);
    }

    public function test_a_manufacturer_books_it_as_a_sales_order_with_products_only(): void
    {
        try {
            Quotations::toSalesOrder($this->quote(), $this->owner->id);
            $this->fail('Typed lines can\'t go on a sales order.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('products only', $e->errors()['convert'][0]);
        }

        $order = Quotations::toSalesOrder($this->quote(0, QuotationKind::Quotation, [['product_id' => $this->almirah->id, 'quantity' => 3, 'unit_price' => 24000]]), $this->owner->id);
        $this->assertSame(1, $order->lines()->count());
        $this->assertSame(QuotationStatus::Accepted, Quotation::where('sales_order_id', $order->id)->sole()->status);
    }

    public function test_declined_and_cancelled_quotations_cant_be_changed(): void
    {
        $quotation = $this->quote();
        Quotations::decline($quotation);

        $this->expectException(ValidationException::class);
        Quotations::toSale($quotation, 0, null, null, $this->owner->id);
    }

    /** 2 almirahs at USD 90 less 5 on the line, plus freight USD 20: USD 195. */
    protected function quoteInDollars(): Quotation
    {
        return Quotations::save(null, $this->shop->id, $this->client->id, QuotationKind::Proforma, '2026-12-10', null, [
            ['product_id' => $this->almirah->id, 'quantity' => 2, 'unit_price' => 90, 'discount' => 5],
            ['product_id' => '', 'description' => 'Sea freight', 'quantity' => 1, 'unit_price' => 20],
        ], 0, null, null, $this->owner->id, 'USD');
    }

    public function test_a_quotation_priced_in_dollars_keeps_them_and_carries_no_sales_tax(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18], null, null);
        $quotation = $this->quoteInDollars();

        $this->assertSame([Currency::USD, 195.0, 'USD 195.00'], [$quotation->currency, $quotation->netTotal(), $quotation->money($quotation->netTotal())]);
        $this->assertSame([0.0, 195.0], [Quotations::totals($quotation)['tax_amount'], Quotations::totals($quotation)['total']]);

        $html = view('pdf.quotation', ['quotation' => $quotation->load(['lines', 'customer', 'shop']), 'shop' => $this->shop->fresh(), 'totals' => Quotations::totals($quotation)])->render();
        foreach (['USD 90.00', 'USD 175.00', 'USD 195.00', 'Prices are in US dollar (USD).'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Rs ', $html);
        $this->assertStringNotContainsString('Sales tax 18%', $html);

        $this->expectException(ValidationException::class);
        Quotations::save(null, $this->shop->id, $this->client->id, QuotationKind::Quotation, '2026-12-10', null, [['product_id' => '', 'description' => 'X', 'quantity' => 1, 'unit_price' => 1]],
            0, null, null, $this->owner->id, 'XYZ');
    }

    public function test_accepted_in_dollars_it_is_billed_in_rupees_at_the_rate_and_keeps_its_dollar_total(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18], null, null);
        $quotation = $this->quoteInDollars();

        foreach ([[0, null, 'exchangeRate'], [100, '280', 'amountPaid']] as [$paid, $rate, $key]) {
            try {
                Quotations::toSale($quotation, $paid, 'cash', null, $this->owner->id, $rate);
                $this->fail("Should refuse: {$key}.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $sale = Quotations::toSale($quotation, 0, null, null, $this->owner->id, '280');

        // USD 195 at Rs 280 = Rs 54,600, with no sales tax; the bill keeps USD 195 owed.
        $this->assertSame([54600.0, 0.0, Currency::USD, 280.0, 195.0], [(float) $sale->total, (float) $sale->tax_amount, $sale->currency, (float) $sale->exchange_rate, (float) $sale->foreign_total]);
        $this->assertSame(195.0, ForeignPayments::foreignDue($sale));
        $almirah = $sale->items->firstWhere('product_id', $this->almirah->id);
        $this->assertSame([25200.0, 5600.0], [(float) $almirah->unit_price, (float) $sale->items->firstWhere('line_kind', SaleLineKind::Custom)->line_total]);
        $this->assertSame(8.0, (float) $this->almirah->fresh()->stock_quantity);
        $this->assertSame([QuotationStatus::Accepted, $sale->id], [$quotation->fresh()->status, $quotation->fresh()->sale_id]);
    }

    public function test_a_dollar_quotation_cant_become_a_rupee_sales_order(): void
    {
        $quotation = Quotations::save(null, $this->shop->id, $this->client->id, QuotationKind::Quotation, '2026-12-10', null, [
            ['product_id' => $this->almirah->id, 'quantity' => 1, 'unit_price' => 90],
        ], 0, null, null, $this->owner->id, 'USD');

        try {
            Quotations::toSalesOrder($quotation, $this->owner->id);
            $this->fail('A sales order is in rupees.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('in USD', $e->errors()['convert'][0]);
        }

        $this->assertSame(QuotationStatus::Open, $quotation->fresh()->status);
    }

    public function test_the_screen_prices_a_quotation_in_dollars_and_asks_the_rate_when_accepted(): void
    {
        Volt::test('quotations.index')
            ->call('openForm')
            ->set('customerId', (string) $this->client->id)
            ->set('currency', 'USD')
            ->set('lines.0.product_id', (string) $this->almirah->id)
            ->assertSet('lines.0.unit_price', '')
            ->assertSee('Prices are in USD, with no sales tax')
            ->set('lines.0.quantity', '1')
            ->set('lines.0.unit_price', '90')
            ->call('save')
            ->assertHasNoErrors();

        $quotation = Quotation::sole();
        $this->assertSame(Currency::USD, $quotation->currency);
        $this->get(route('quotations.index'))->assertOk()->assertSee('USD 90.00');

        Volt::test('quotations.index')->call('openForm', $quotation->id)->assertSet('currency', 'USD');
        Volt::test('quotations.index')->call('startConvert', $quotation->id)
            ->assertSee('Exchange rate')->assertDontSee('A sales order: deliver later')->assertDontSee('Paid now (Rs)')
            ->call('convert')->assertHasErrors('exchangeRate')
            ->set('exchangeRate', '280')->call('convert')->assertHasNoErrors();
        $this->assertSame(25200.0, (float) $quotation->fresh()->sale->total);
    }

    public function test_the_quotations_screen_saves_and_converts_one(): void
    {
        Volt::test('quotations.index')
            ->call('openForm')
            ->set('customerId', (string) $this->client->id)
            ->set('lines.0.product_id', (string) $this->almirah->id)
            ->set('lines.0.quantity', '1')
            ->set('lines.0.unit_price', '25000')
            ->call('save')
            ->assertHasNoErrors();

        $quotation = Quotation::sole();
        $this->get(route('quotations.index'))->assertOk()->assertSee('QT-0001')->assertSee('Hamza Traders');

        Volt::test('quotations.index')->call('startConvert', $quotation->id)->set('convertTo', 'sale')->set('amountPaid', '0')->call('convert')->assertHasNoErrors();
        $this->assertSame(QuotationStatus::Accepted, $quotation->fresh()->status);

        // Another shop's user can't open this shop's quotation.
        $other = \App\Models\Shop::create(['name' => 'Other', 'business_category' => 'manufacturer']);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
        $this->get(route('quotations.pdf', $quotation))->assertNotFound();
    }
}
