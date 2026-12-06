<?php

namespace Tests\Feature;

use App\Actions\ClientWithholding;
use App\Actions\CreateSale;
use App\Actions\StartLedger;
use App\Enums\SalePaymentMethod;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\LedgerAccount;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Income tax a client keeps back when paying (Company group P1): recorded
 * against the invoice with its certificate, settling that part of the bill
 * without money moving, held as Tax Deducted by Customers in the ledger,
 * never counted as cash, and undone by a reversal.
 */
class ClientWithholdingTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Sale $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
        $this->invoice = CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-01', amountPaid: 0, paymentMethod: null,
            services: [['kind' => 'custom', 'name' => 'Website', 'unit_price' => 100000, 'quantity' => 1]]);
    }

    public function test_withheld_tax_settles_its_part_of_the_bill_without_money_moving(): void
    {
        $this->invoice->payments()->create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'amount' => 90000, 'payment_date' => '2026-12-10', 'payment_method' => 'cash']);
        $payment = ClientWithholding::record($this->invoice, 10000, 'WHT-4471', '2026-12-10', $this->owner->id);

        $this->assertSame([SalePaymentMethod::TaxWithheld, 'Certificate WHT-4471'], [$payment->payment_method, $payment->note]);
        $this->assertSame(0.0, $this->invoice->fresh()->amountDue());
        $this->assertSame(10000.0, ClientWithholding::onSale($this->invoice));

        $cash = (new MoneyFlow($this->shop->id))->movements('2026-12-10', '2026-12-10');
        $this->assertSame(90000.0, round((float) $cash->sum('amount'), 2), 'Only the money that came in counts.');
    }

    public function test_it_is_checked(): void
    {
        foreach ([[0, '2026-12-10'], [100001, '2026-12-10'], [1000, '2026-11-30'], [1000, '2026-12-11']] as [$amount, $date]) {
            try {
                ClientWithholding::record($this->invoice, $amount, null, $date, $this->owner->id);
                $this->fail("Should refuse $amount on $date");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        // It is never picked as a way of paying at the counter.
        $this->expectException(ValidationException::class);
        SalePaymentMethod::paymentAttributes('tax_withheld', null, $this->shop->id, 100);
    }

    public function test_a_mistake_is_reversed_once(): void
    {
        $payment = ClientWithholding::record($this->invoice, 10000, null, null, $this->owner->id);
        ClientWithholding::reverse($payment, $this->owner->id);

        $this->assertSame(100000.0, $this->invoice->fresh()->amountDue());
        $this->assertSame(0.0, ClientWithholding::onSale($this->invoice));

        $this->expectException(ValidationException::class);
        ClientWithholding::reverse($payment, $this->owner->id);
    }

    public function test_the_ledger_holds_it_as_tax_deducted_by_customers(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }
        ClientWithholding::record($this->invoice, 10000, 'WHT-1', null, $this->owner->id);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);

        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $id = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::TAX_DEDUCTED_BY_CUSTOMERS)->value('id');
        $this->assertSame(10000.0, round(DB::table('ledger_lines')->where('ledger_account_id', $id)->sum('amount_paise') / 100, 2));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));
    }

    public function test_it_is_recorded_from_the_invoice_page_for_companies_only(): void
    {
        Volt::test('sales.show', ['sale' => $this->invoice])
            ->set('withheldAmount', '5000')->set('withheldCertificate', 'C-9')
            ->call('recordWithholding')->assertHasNoErrors();
        $this->assertSame(1, SalePayment::where('payment_method', 'tax_withheld')->count());
        $this->get(route('sales.show', $this->invoice))->assertSee('Tax withheld by client');

        $this->openCompany('kiryana');
        $sale = CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 0, paymentMethod: null,
            services: [['kind' => 'custom', 'name' => 'Delivery', 'unit_price' => 500, 'quantity' => 1]]);
        $this->get(route('sales.show', $sale))->assertDontSee('data-withholding-form', false);
    }
}
