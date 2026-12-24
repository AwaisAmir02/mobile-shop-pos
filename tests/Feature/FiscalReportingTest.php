<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\FiscalReporting;
use App\Actions\SalesTaxSettings;
use App\Actions\TaxAuthorityConnections;
use App\Enums\ConnectionStatus;
use App\Enums\FbrActivity;
use App\Enums\FbrSaleType;
use App\Enums\FbrSector;
use App\Enums\FiscalKind;
use App\Enums\FiscalStatus;
use App\Enums\KpRestaurantType;
use App\Enums\Province;
use App\Enums\TaxAuthority;
use App\Fiscal\TaxRules;
use App\Models\FiscalSubmission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Models\TaxAuthorityConnection;
use App\Models\User;
use App\Services\InvoicePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Reporting bills to FBR, PRA, SRB and KPRA through the shop's own
 * connection, against the request and answer shapes in each authority's
 * developer document. No real authority is called: every answer is faked.
 */
class FiscalReportingTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Product $chair;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('trading_company');
        $this->chair = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Office chair', 'unit' => 'piece', 'price' => 10000,
            'cost_price' => 1, 'stock_quantity' => 0, 'hs_code' => '9401.3000', 'details' => ['category' => 'Finished goods']]);
        CreateStockIn::handle([['product_id' => $this->chair->id, 'quantity' => 50, 'cost_price' => 6000, 'selling_price' => 10000]],
            $this->vendor->id, 'paid', null, '2026-12-01', null, $this->owner->id);
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 18, 'inclusive' => false], '1234567-8', '3277876100000', Province::Punjab->value);
        $this->shop->refresh();
    }

    protected function sell(int $quantity = 1, ?string $paymentMethod = null, float $paid = 0): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => $quantity, 'discount' => 0]], invoiceDiscount: 0,
            customerId: $this->client->id, userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: $paid, paymentMethod: $paymentMethod, salesTax: true)->fresh();
    }

    protected function connect(TaxAuthority $authority, array $fields, array $settings = []): TaxAuthorityConnection
    {
        if ($authority !== TaxRules::suggestedAuthority($this->shop)) {
            TaxAuthorityConnections::choose($this->shop, $authority->value);
            $this->shop->refresh();
        }

        return TaxAuthorityConnections::save($this->shop, $authority, $fields, $settings + ['environment' => 'sandbox'], $this->owner->id);
    }

    protected function fbrAccepts(string $number = '7000007DI1747119701593'): void
    {
        Http::fake(['gw.fbr.gov.pk/*' => Http::response(['invoiceNumber' => $number, 'dated' => '2026-12-10 13:00:00',
            'validationResponse' => ['statusCode' => '00', 'status' => 'Valid', 'error' => '', 'invoiceStatuses' => [
                ['itemSNo' => '1', 'statusCode' => '00', 'status' => 'Valid', 'invoiceNo' => $number.'-1', 'errorCode' => '', 'error' => ''],
            ]]])]);
    }

    public function test_without_a_connection_nothing_is_sent_and_the_shops_own_sales_tax_still_works(): void
    {
        Http::fake();
        $sale = $this->sell();

        $this->assertSame(1800.0, (float) $sale->tax_amount);
        $this->assertSame(0, FiscalSubmission::count());
        $this->assertNull($sale->fiscal_invoice_no);
        Http::assertNothingSent();
    }

    public function test_the_rules_point_goods_to_fbr_and_services_to_the_province_with_suggested_rates(): void
    {
        $this->assertSame(TaxAuthority::Fbr, TaxRules::suggestedAuthority($this->shop));
        $this->assertSame(FbrActivity::Importer, TaxRules::defaultActivity($this->shop));

        $restaurant = Shop::create(['name' => 'Karahi House', 'business_category' => 'restaurant', 'province' => Province::Sindh]);
        $salon = Shop::create(['name' => 'Glow', 'business_category' => 'salon', 'province' => Province::KhyberPakhtunkhwa]);
        $agency = Shop::create(['name' => 'Ads Co', 'business_category' => 'agency', 'province' => Province::Punjab]);

        $this->assertSame(TaxAuthority::Srb, TaxRules::suggestedAuthority($restaurant));
        $this->assertSame(TaxAuthority::Kpra, TaxRules::suggestedAuthority($salon));
        $this->assertSame(TaxAuthority::Pra, TaxRules::suggestedAuthority($agency));

        $this->assertSame(['rate' => 15.0, 'card_rate' => 8.0], array_slice(TaxRules::suggestedRates($restaurant, TaxAuthority::Srb), 0, 2));
        $this->assertSame(['rate' => 16.0, 'card_rate' => 5.0], array_slice(TaxRules::suggestedRates($restaurant, TaxAuthority::Pra), 0, 2));
        $this->assertSame(['rate' => 2.0, 'card_rate' => 2.0], array_slice(TaxRules::suggestedRates($restaurant, TaxAuthority::Kpra, KpRestaurantType::Dhaba), 0, 2));
        $this->assertSame(['rate' => 10.0, 'card_rate' => 6.0], array_slice(TaxRules::suggestedRates($restaurant, TaxAuthority::Kpra), 0, 2));

        $this->assertContains('SN026', TaxRules::fbrScenarios(FbrActivity::Retailer, FbrSector::AllOther));
        $this->assertSame(['SN018', 'SN019'], TaxRules::fbrScenarios(FbrActivity::ServiceProvider, FbrSector::Services));
        $this->assertContains('SN003', TaxRules::fbrScenarios(FbrActivity::Manufacturer, FbrSector::Steel));

        // The suggestion is copied into the shop's own settings, which it can still change.
        TaxAuthorityConnections::applyRates($restaurant, TaxAuthority::Srb);
        $restaurant->refresh();
        $this->assertTrue($restaurant->sales_tax_enabled);
        $this->assertSame([15.0, 8.0, 'SRB'], [(float) $restaurant->sales_tax_rate, (float) $restaurant->sales_tax_card_rate, $restaurant->sales_tax_authority]);
    }

    public function test_credentials_are_encrypted_and_belong_to_their_shop_only(): void
    {
        $connection = $this->connect(TaxAuthority::Fbr, ['token' => 'secret-fbr-token-123']);

        $raw = DB::table('tax_authority_connections')->where('id', $connection->id)->value('credentials');
        $this->assertStringNotContainsString('secret-fbr-token-123', $raw);
        $this->assertSame('secret-fbr-token-123', $connection->fresh()->credential('token'));
        $this->assertArrayNotHasKey('credentials', $connection->fresh()->toArray());

        $other = Shop::create(['name' => 'Other', 'business_category' => 'trading_company']);
        $otherOwner = User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]);
        $this->actingAs($otherOwner);
        $this->assertSame(0, TaxAuthorityConnection::count(), 'Another shop never sees this connection');
        $this->assertNull(FiscalReporting::connectionFor($other));

        // A secret left blank keeps the saved one.
        $this->actingAs($this->owner);
        TaxAuthorityConnections::save($this->shop, TaxAuthority::Fbr, ['token' => ''], ['environment' => 'production'], $this->owner->id);
        $this->assertSame('secret-fbr-token-123', $connection->fresh()->credential('token'));
    }

    public function test_an_fbr_bill_is_posted_to_the_sandbox_with_the_di_shape_and_prints_the_number_qr_and_logo(): void
    {
        $this->fbrAccepts();
        $this->connect(TaxAuthority::Fbr, ['token' => 'tok-sb'], ['activity' => 'importer']);

        $sale = $this->sell(2)->fresh();

        Http::assertSent(function (Request $request) {
            $body = $request->data();
            $item = $body['items'][0] ?? [];

            return $request->url() === 'https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata_sb'
                && $request->hasHeader('Authorization', 'Bearer tok-sb')
                && $body['invoiceType'] === 'Sale Invoice' && $body['invoiceDate'] === '2026-12-10'
                && $body['sellerNTNCNIC'] === '1234567' && $body['sellerProvince'] === 'PUNJAB'
                && $body['buyerNTNCNIC'] === '1234567' && $body['buyerRegistrationType'] === 'Registered'
                && $body['scenarioId'] === 'SN001'
                && $item['hsCode'] === '9401.3000' && $item['rate'] === '18%' && $item['quantity'] == 2
                && $item['valueSalesExcludingST'] == 20000 && $item['salesTaxApplicable'] == 3600 && $item['totalValues'] == 23600
                && $item['saleType'] === 'Goods at standard rate (default)' && $item['uoM'] === 'Numbers, pieces, units'
                && ! str_contains(json_encode($body), 'tok-sb');
        });

        $this->assertSame('7000007DI1747119701593', $sale->fiscal_invoice_no);
        $this->assertSame(TaxAuthority::Fbr, $sale->fiscal_authority);
        $submission = FiscalSubmission::sole();
        $this->assertSame(FiscalStatus::Accepted, $submission->status);
        $this->assertStringNotContainsString('tok-sb', json_encode($submission->payload));
        $this->assertNotNull(TaxAuthorityConnection::sole()->verified_at, 'The first accepted bill confirms the connection');

        $fiscal = app(InvoicePdfService::class)->viewData($sale)['fiscal'];
        $this->assertSame(['FBR', '7000007DI1747119701593', 25.4, true], [$fiscal['authority'], $fiscal['number'], $fiscal['qr_mm'], $fiscal['test']]);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $fiscal['logo']);
        $html = view('pdf.invoice', app(InvoicePdfService::class)->viewData($sale))->render();
        $this->assertStringContainsString('FBR invoice 7000007DI1747119701593 (sandbox test)', $html);
        $this->assertStringContainsString('data-fbr-logo', $html);
    }

    public function test_production_posts_without_the_sandbox_suffix_or_scenario(): void
    {
        $this->fbrAccepts();
        $this->connect(TaxAuthority::Fbr, ['token' => 'tok-live'], ['environment' => 'production']);
        $this->sell();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://gw.fbr.gov.pk/di_data/v1/di/postinvoicedata'
            && ! array_key_exists('scenarioId', $request->data()));
        $this->assertFalse(\App\Fiscal\FiscalPrint::isTest(Sale::sole()));
    }

    public function test_a_bill_fbr_cant_take_is_stopped_here_or_by_fbr_and_sent_again_once_fixed(): void
    {
        Http::fake(['gw.fbr.gov.pk/*' => Http::sequence()
            ->push(['dated' => '2026-12-10', 'validationResponse' => ['statusCode' => '01', 'status' => 'Invalid', 'errorCode' => '0052',
                'error' => 'Provide proper HS Code with invoice no. null', 'invoiceStatuses' => null]])
            ->push(['invoiceNumber' => '7000007DI1', 'validationResponse' => ['statusCode' => '00', 'status' => 'Valid', 'error' => '', 'invoiceStatuses' => []]])]);
        $this->connect(TaxAuthority::Fbr, ['token' => 'tok']);

        // No HS code: stopped before anything is sent.
        $this->chair->update(['hs_code' => null]);
        $sale = $this->sell();
        $submission = FiscalSubmission::sole();
        $this->assertSame(FiscalStatus::Rejected, $submission->status);
        $this->assertStringContainsString('"Office chair" has no HS code', $submission->error);
        Http::assertNothingSent();

        // Fixed, sent again, and turned down by FBR with its own message.
        $this->chair->update(['hs_code' => '9401.3000']);
        $submission = FiscalReporting::resend($submission);
        $this->assertSame(FiscalStatus::Rejected, $submission->status);
        $this->assertStringContainsString('0052 Provide proper HS Code', $submission->error);

        $submission = FiscalReporting::resend($submission);
        $this->assertSame(FiscalStatus::Accepted, $submission->status);
        $this->assertSame('7000007DI1', $sale->fresh()->fiscal_invoice_no);

        // Exempt goods on a taxed bill can't be reported as charged.
        $this->chair->update(['fbr_sale_type' => FbrSaleType::Exempt]);
        $this->sell();
        $this->assertStringContainsString('is exempt goods, but the bill charged it tax', FiscalSubmission::latest('id')->first()->error);
    }

    public function test_an_unreachable_authority_is_tried_again_later_and_refused_credentials_flag_the_connection(): void
    {
        Http::fake(['gw.fbr.gov.pk/*' => Http::sequence()
            ->pushResponse(Http::failedConnection())
            ->push(['message' => 'Unauthorized'], 401)]);
        $connection = $this->connect(TaxAuthority::Fbr, ['token' => 'tok']);

        $this->sell();
        $submission = FiscalSubmission::sole();
        $this->assertSame(FiscalStatus::Pending, $submission->status);
        $this->assertSame(1, $submission->attempts);
        $this->assertTrue($submission->next_attempt_at->isFuture());

        $this->assertSame(0, FiscalReporting::sendDue(), 'Not before its time');
        $this->travel(2)->minutes();
        $this->artisan('fiscal:send')->assertSuccessful();

        $submission->refresh();
        $this->assertSame(FiscalStatus::Rejected, $submission->status);
        $this->assertStringContainsString('refused the credentials (HTTP 401)', $submission->error);
        $this->assertSame(ConnectionStatus::Error, $connection->fresh()->status);
    }

    public function test_pra_gets_its_invoice_model_and_a_cancelled_bill_goes_as_a_credit_invoice(): void
    {
        Http::fake(['ims.pral.com.pk/*' => Http::sequence()
            ->push(['InvoiceNumber' => '126983DJCN820607', 'Code' => '100', 'Response' => 'Invoice received successfully', 'Errors' => null])
            ->push(['InvoiceNumber' => '126983DJCN820608', 'Code' => '100', 'Response' => 'Invoice received successfully', 'Errors' => null])]);
        $this->connect(TaxAuthority::Pra, ['pos_id' => '345678', 'token' => 'pra-token'], ['environment' => 'production']);

        $sale = $this->sell();

        Http::assertSent(function (Request $request) use ($sale) {
            $b = $request->data();

            return $request->url() === 'https://ims.pral.com.pk/ims/production/api/Live/PostData' && $request->hasHeader('Authorization', 'Bearer pra-token')
                && $b['POSID'] === 345678 && $b['USIN'] === $sale->invoiceNumber() && $b['InvoiceType'] === 1 && $b['PaymentMode'] === 1
                && $b['TotalSaleValue'] == 10000 && $b['TotalTaxCharged'] == 1800 && $b['TotalBillAmount'] == 11800
                && $b['Items'][0]['PCTCode'] === '94013000' && $b['Items'][0]['TaxRate'] == 18 && $b['Items'][0]['TaxCharged'] == 1800;
        });

        $sale->refresh();
        $this->assertSame('126983DJCN820607', $sale->fiscal_invoice_no);
        $this->assertSame('https://reg.pra.punjab.gov.pk/IMSFiscalReport/SearchPOSInvoice_Report.aspx?PRAInvNo=126983DJCN820607', $sale->fiscal_qr);

        CancelSale::handle($sale, $this->owner->id, 'Wrong item');

        Http::assertSent(fn (Request $request) => ($request->data()['InvoiceType'] ?? null) === 3 && $request->data()['RefUSIN'] === $sale->invoiceNumber()
            && $request->data()['USIN'] === $sale->invoiceNumber().'-C');
        $reversal = FiscalSubmission::where('kind', FiscalKind::Reversal->value)->sole();
        $this->assertSame([FiscalStatus::Accepted, '126983DJCN820608'], [$reversal->status, $reversal->fiscal_number]);
    }

    public function test_srb_gets_sums_that_meet_its_own_checks_and_its_qr_link(): void
    {
        Http::fake(['pos.srb.gos.pk/*' => Http::sequence()
            ->push(['srbInvoiceId' => '33126066A22', 'resCode' => '00',
                'QRCodeLink' => 'https://apps.srb.gos.pk/InvoiceVerification/MobileInvoiceStatus.jsp?invoiceVerification=33126066A22'])
            ->push(['srbInvoiceId' => '33126066A23', 'resCode' => '00', 'QRCodeLink' => 'x'])]);
        $this->shop->update(['province' => Province::Sindh]);
        $this->connect(TaxAuthority::Srb, ['pos_id' => '331', 'business_name' => 'Lahore Steel & Co.', 'pos_user' => 'u1', 'pos_pass' => 'p1']);

        $account = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'Bank']);
        $sale = CreateSale::handle(lines: [['product_id' => $this->chair->id, 'quantity' => 1, 'discount' => 0]], invoiceDiscount: 0, customerId: $this->client->id,
            userId: $this->owner->id, saleDate: '2026-12-10', amountPaid: 11800, paymentMethod: 'account', shopAccountId: $account->id, salesTax: true)->fresh();

        Http::assertSent(function (Request $request) {
            $b = $request->data();
            $formula = round(($b['saleValue'] + $b['serviceCharges'] + $b['extraCharges']) * $b['rateValue'] / 100, 2);

            return $b['posId'] === 331 && $b['name'] === 'Lahore Steel  Co' && $b['ntn'] === '1234567' && $b['transType'] === 'Test'
                && $b['modeOfPay'] === 'Card' && $b['posUser'] === 'u1' && $b['posPass'] === 'p1'
                && $formula == $b['taxAmount'] && $b['netAmount'] == $b['saleValue'] + $b['taxAmount'] - $b['discountAmount'];
        });

        $sale->refresh();
        $this->assertSame('33126066A22', $sale->fiscal_invoice_no);
        $this->assertStringContainsString('invoiceVerification=33126066A22', $sale->fiscal_qr);
        $this->assertStringNotContainsString('p1', json_encode(FiscalSubmission::sole()->payload), 'The password is never kept with the bill');

        CancelSale::handle($sale, $this->owner->id, 'Returned');
        Http::assertSent(fn (Request $request) => ($request->data()['invoiceType'] ?? null) === 2 && $request->data()['invoiceId'] === $sale->invoiceNumber().'-R');
    }

    public function test_kpra_records_the_bill_and_its_credit_note(): void
    {
        Http::fake([
            'kpra.gov.pk/api/rims-integration' => Http::response(['message' => 'Invoice created successfully.', 'data' => ['transaction_id' => 8843481]], 201),
            'kpra.gov.pk/api/kpra-credit-note' => Http::response(['message' => 'Credit note recorded', 'data' => ['transaction_id' => 8843481]], 201),
        ]);
        $this->shop->update(['province' => Province::KhyberPakhtunkhwa]);
        $connection = $this->connect(TaxAuthority::Kpra, ['pos_id' => 'K123456', 'key' => 'KPRA@123a'], ['environment' => 'sandbox']);
        $this->assertSame('production', $connection->setting('environment'), 'KPRA has one address');

        $sale = $this->sell();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://kpra.gov.pk/api/rims-integration'
            && $request->data()['pos_id'] === 'K123456' && $request->data()['key'] === 'KPRA@123a' && $request->data()['invoice_no'] === $sale->invoiceNumber()
            && $request->data()['amount'] == 10000 && $request->data()['tax_amount'] == 1800 && $request->data()['total_amount'] == 11800
            && $request->data()['date_time'] === '2026-12-10 13:00:00' && $request->data()['payment_mode'] === 1);

        $sale->refresh();
        $this->assertSame('8843481', $sale->fiscal_invoice_no);
        $this->assertSame('https://kpra.gov.pk/api/?pos_id=K123456&invoice_no='.$sale->invoiceNumber(), $sale->fiscal_qr);

        CancelSale::handle($sale, $this->owner->id, 'Wrong table');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://kpra.gov.pk/api/kpra-credit-note'
            && $request->data()['credit_note_no'] === $sale->invoiceNumber().'-C' && $request->data()['note_type'] === 'full' && $request->data()['reason'] === 'Wrong table');
    }

    public function test_a_cancelled_fbr_bill_is_left_to_record_by_hand_and_an_unsent_one_is_simply_dropped(): void
    {
        $this->fbrAccepts();
        $this->connect(TaxAuthority::Fbr, ['token' => 'tok']);
        $sale = $this->sell();

        CancelSale::handle($sale, $this->owner->id, 'Wrong buyer');
        $reversal = FiscalSubmission::where('kind', FiscalKind::Reversal->value)->sole();
        $this->assertSame(FiscalStatus::Manual, $reversal->status);
        $this->assertStringContainsString('through your licensed integrator or IRIS', $reversal->error);

        $this->chair->update(['hs_code' => null]);
        $unsent = $this->sell();
        CancelSale::handle($unsent, $this->owner->id, 'Typo');
        $this->assertSame(0, FiscalSubmission::where('sale_id', $unsent->id)->count());
    }

    public function test_the_tax_authorities_screen_connects_and_never_shows_a_saved_secret(): void
    {
        Volt::test('settings.tax-authorities')
            ->assertSee('We can\'t connect you to FBR ourselves.', false)
            ->assertSee('Sales Tax General Order 46/2026')
            ->assertSee('FBR (suggested)')
            ->call('edit', 'fbr')->assertSee('SN024')->assertDontSee('SN026')
            ->set('fields.token', 'my-secret-token')->set('environment', 'sandbox')->call('save')->assertHasNoErrors()
            ->call('edit', 'fbr')->assertSet('fields.token', '')->assertDontSee('my-secret-token');

        $this->assertSame('my-secret-token', TaxAuthorityConnection::sole()->credential('token'));

        Volt::test('settings.tax-authorities')->call('edit', 'pra')->set('fields.pos_id', 'abc')->set('fields.token', 't')->call('save')
            ->assertHasErrors('fields.pos_id');

        Volt::test('settings.tax-authorities')->set('reportTo', 'pra')->call('saveReportTo');
        $this->assertSame(TaxAuthority::Pra, $this->shop->fresh()->fiscal_authority);

        $this->get(route('settings.index', ['tab' => 'integrations', 'section' => 'tax']))->assertOk()->assertSee('data-tax-authorities', false);
        $this->get(route('settings.index', ['tab' => 'sales-tax']))->assertOk()->assertSee('data-tax-connect-link', false);
    }

    public function test_only_the_owner_manages_tax_authorities_and_a_school_has_none(): void
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Manager', 'permissions' => ['settings-integrations', 'sales']]);
        $manager = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->actingAs($manager);
        Volt::test('settings.tax-authorities')->assertForbidden();

        $school = Shop::create(['name' => 'School', 'business_category' => 'school']);
        $head = User::factory()->create(['shop_id' => $school->id, 'is_owner' => true]);
        $this->actingAs($head);
        Volt::test('settings.tax-authorities')->assertForbidden();
    }

    public function test_the_section_appears_once_the_shop_charges_sales_tax_or_is_connected(): void
    {
        $this->assertTrue(TaxRules::offeredTo($this->owner));

        SalesTaxSettings::save($this->shop, ['enabled' => false, 'rate' => 18, 'inclusive' => false], '1234567-8', '3277876100000', Province::Punjab->value);
        $this->owner->unsetRelation('shop');
        $this->assertFalse(TaxRules::offeredTo($this->owner));
        $this->actingAs($this->owner)->get(route('settings.index', ['tab' => 'sales-tax']))->assertOk()->assertDontSee('data-tax-connect-link', false);

        TaxAuthorityConnection::create(['shop_id' => $this->shop->id, 'authority' => TaxAuthority::Fbr, 'credentials' => ['token' => 'x'],
            'settings' => ['environment' => 'sandbox'], 'status' => ConnectionStatus::Connected]);
        $this->owner->unsetRelation('shop');
        $this->assertTrue(TaxRules::offeredTo($this->owner));
    }

    public function test_the_product_form_keeps_the_fbr_sale_type_and_the_sale_page_shows_the_report(): void
    {
        Http::fake(['gw.fbr.gov.pk/*' => Http::response(['validationResponse' => ['statusCode' => '01', 'errorCode' => '0046', 'error' => 'Provide rate.']])]);
        $this->connect(TaxAuthority::Fbr, ['token' => 'tok']);

        Volt::test('products.index')->call('openEdit', $this->chair->id)->assertSee('FBR sale type')
            ->set('fbr_sale_type', 'bogus')->call('save')->assertHasErrors('fbr_sale_type');
        $this->chair->update(['fbr_sale_type' => FbrSaleType::ThirdSchedule, 'fbr_uom' => 'KG']);
        Volt::test('products.index')->call('openEdit', $this->chair->id)->assertSet('fbr_sale_type', 'third_schedule')->assertSet('fbr_uom', 'KG');

        $sale = $this->sell();
        Http::assertSent(fn (Request $request) => $request->data()['items'][0]['saleType'] === '3rd Schedule Goods'
            && $request->data()['items'][0]['fixedNotifiedValueOrRetailPrice'] == 10000 && $request->data()['scenarioId'] === 'SN008');

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('data-fiscal-status', false)->assertSee('0046 Provide rate.');
        Volt::test('sales.fiscal-status', ['saleId' => $sale->id])->call('resend', FiscalSubmission::sole()->id)->assertOk();
    }
}
