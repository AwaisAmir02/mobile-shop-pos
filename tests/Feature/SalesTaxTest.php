<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CreateSale;
use App\Actions\SaleReturns;
use App\Actions\SalesTaxSettings;
use App\Actions\StartLedger;
use App\Actions\UpdateSale;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\LedgerAccount;
use App\Models\Product;
use App\Models\Sale;
use App\Models\ShopAccount;
use App\Support\SalesTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Sales tax at the shop's own rates for any business (Company group P1,
 * generalised from the Food group's): the settings, the register's preview
 * and bill, the card rate, inclusive prices, the invoice with both tax
 * numbers, the ledger, and a taxed bill being cancelled rather than edited.
 */
class SalesTaxTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Product $chair;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('trading_company');
        $this->chair = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Office chair', 'unit' => 'piece', 'price' => 10000, 'cost_price' => 6000, 'stock_quantity' => 0, 'details' => ['category' => 'Finished goods']]);
        \App\Actions\CreateStockIn::handle([['product_id' => $this->chair->id, 'quantity' => 10, 'cost_price' => 6000, 'selling_price' => 10000]], $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
    }

    protected function taxAt(float $rate, ?float $cardRate = null, bool $inclusive = false): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => $rate, 'card_rate' => $cardRate, 'inclusive' => $inclusive], '1234567-8', '3277876100000');
        $this->shop->refresh();
    }

    public function test_the_settings_are_checked_and_the_card_rate_defaults_to_the_standard_rate(): void
    {
        $this->assertSame(18.0, SalesTaxSettings::columns(['enabled' => true, 'rate' => '18'])['sales_tax_card_rate']);
        $this->assertSame(5.0, SalesTaxSettings::columns(['enabled' => true, 'rate' => '18', 'card_rate' => '5'])['sales_tax_card_rate']);

        foreach ([['rate' => '51'], ['rate' => '-1'], ['rate' => 'abc'], ['rate' => '0']] as $bad) {
            try {
                SalesTaxSettings::columns(['enabled' => true] + $bad);
                $this->fail('Should refuse '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('taxRate', $e->errors());
            }
        }

        $this->assertSame(SalesTax::none(), SalesTax::compute($this->shop, 1000, 'cash', null), 'Off until switched on.');
    }

    public function test_the_register_adds_tax_on_top_at_the_cash_or_card_rate(): void
    {
        $this->taxAt(18, 5);
        $meezan = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'Bank']);

        // 2 chairs less a 1,000 discount = 19,000; 18% = 3,420.
        $register = Livewire::test('sales.create')->set('customerId', (string) $this->client->id)->call('addToCart', $this->chair->id)->set('cart.'.$this->chair->id.'.quantity', 2)->set('invoiceDiscount', '1000')->set('paymentMethod', 'cash');
        $register->assertSee('Sales tax 18%')->assertSee('Rs 22,420.00');
        $register->call('completeSale')->assertHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame([3420.0, 18.0, false, 22420.0, 0.0], [(float) $sale->tax_amount, (float) $sale->tax_rate, (bool) $sale->tax_inclusive, (float) $sale->total, $sale->amountDue()]);

        // Paid into the bank: 5%.
        Livewire::test('sales.create')->call('addToCart', $this->chair->id)->set('paymentMethod', (string) $meezan->id)->assertSee('Sales tax 5%')->call('completeSale')->assertHasNoErrors();
        $this->assertSame([500.0, 10500.0], [(float) Sale::latest('id')->first()->tax_amount, (float) Sale::latest('id')->first()->total]);
    }

    public function test_inclusive_prices_hold_the_tax_and_add_nothing(): void
    {
        $this->taxAt(18, null, true);

        $sale = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 10000, paymentMethod: 'cash', salesTax: true);

        $this->assertSame([1525.42, 10000.0], [(float) $sale->tax_amount, (float) $sale->total]);
    }

    public function test_a_sale_not_asked_to_carry_tax_carries_none(): void
    {
        $this->taxAt(18);

        $sale = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 10000, paymentMethod: 'cash');

        $this->assertSame([0.0, 10000.0], [(float) $sale->tax_amount, (float) $sale->total], 'Only screens that bill with tax pass salesTax: true.');
    }

    public function test_the_invoice_is_a_sales_tax_invoice_with_both_tax_numbers(): void
    {
        $this->taxAt(18);
        $sale = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 0, paymentMethod: null, salesTax: true);

        $html = view('pdf.invoice', ['sale' => $sale->load(['items', 'shop', 'user', 'payments'])])->render();
        foreach (['Sales Tax Invoice', 'NTN 1234567-8', 'STRN 3277876100000', 'Hamza Traders', '1234567-8', '3277876123456', 'Sales tax 18%', '1,800.00', '11,800.00'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('Sales tax 18%')->assertSee('1,800.00');

        $untaxed = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 0, paymentMethod: null);
        $this->assertStringNotContainsString('Sales Tax Invoice', view('pdf.invoice', ['sale' => $untaxed->load(['items', 'shop', 'user', 'payments'])])->render());
    }

    public function test_a_taxed_bill_is_cancelled_and_issued_again_rather_than_edited_or_returned(): void
    {
        $this->taxAt(18);
        $sale = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 2, 'discount' => 0]], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 0, paymentMethod: null, salesTax: true);

        try {
            SaleReturns::create($sale, [array_key_first(SaleReturns::groups($sale)) => ['quantity' => 1, 'disposition' => 'restock']], 'cash', null, 'Changed mind', $this->owner->id);
            $this->fail('A taxed bill should not take a return.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sales tax', strtolower(collect($e->errors())->flatten()->first()));
        }

        CancelSale::handle($sale, $this->owner->id, 'Wrong quantity');
        $this->assertSame(10.0, (float) $this->chair->fresh()->stock_quantity);
    }

    public function test_the_tax_is_held_as_payable_in_the_ledger(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }
        $this->taxAt(18);
        CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 11800, paymentMethod: 'cash', salesTax: true);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);

        $id = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::SALES_TAX_PAYABLE)->value('id');
        $this->assertSame(-1800.0, round(DB::table('ledger_lines')->where('ledger_account_id', $id)->sum('amount_paise') / 100, 2));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));
    }

    public function test_settings_has_a_sales_tax_tab_except_for_food_and_schools(): void
    {
        $this->get(route('settings.index', ['tab' => 'sales-tax']))->assertOk()->assertSee('data-tax-disclaimer', false);

        Volt::test('settings.sales-tax')
            ->set('enabled', true)->set('rate', '17')->set('cardRate', '')->set('ntn', '7654321-0')
            ->call('save')->assertHasNoErrors();
        $this->assertSame([true, 17.0, 17.0, '7654321-0'], [(bool) $this->shop->fresh()->sales_tax_enabled, (float) $this->shop->fresh()->sales_tax_rate, (float) $this->shop->fresh()->sales_tax_card_rate, $this->shop->fresh()->ntn]);

        foreach (['restaurant', 'school'] as $category) {
            $this->openCompany($category);
            $this->get(route('settings.index'))->assertOk()->assertDontSee("setTab('sales-tax')", false);
        }
    }
}
