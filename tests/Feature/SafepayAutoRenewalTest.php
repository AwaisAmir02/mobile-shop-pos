<?php

namespace Tests\Feature;

use App\Actions\AutoRenewals;
use App\Actions\ServiceReminders;
use App\Enums\AutoRenewalStatus;
use App\Enums\ConnectionStatus;
use App\Enums\PaymentGateway;
use App\Enums\SaleLineKind;
use App\Models\AutoRenewalCharge;
use App\Models\Membership;
use App\Models\MembershipAutoRenewal;
use App\Models\PaymentGatewayConnection;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Payments\Safepay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/**
 * Automatic membership renewal through the shop's own Safepay account: the
 * member approves a Safepay plan once, Safepay charges it, and each charge it
 * reports by signed webhook becomes one renewal bill here.
 */
class SafepayAutoRenewalTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected PaymentGatewayConnection $safepay;

    protected function setUp(): void
    {
        parent::setUp();
        // WhatsApp Messaging on, so the manual renewal reminder runs for this gym.
        $this->openServiceShop('gym', ['whatsapp_messaging_enabled' => true]);
        Http::fake([
            'sandbox.api.getsafepay.com/client/passport/v1/token' => fn ($request) => $request->header('X-SFPY-MERCHANT-SECRET')[0] === 'sec_good'
                ? Http::response(['data' => 'passport-token-123'])
                : Http::response(['message' => 'unauthorised'], 401),
        ]);

        Volt::test('settings.safepay')->call('edit')
            ->set('secretKey', 'sec_good')->set('webhookSecret', 'whsec_1')->set('environment', 'sandbox')->set('shopAccountId', (string) $this->bank->id)
            ->call('save')->assertHasNoErrors();
        $this->safepay = PaymentGatewayConnection::where('gateway', PaymentGateway::Safepay->value)->firstOrFail();
        $this->monthly->update(['safepay_plan_id' => 'plan_monthly_1']);
        $this->bill([['kind' => 'membership', 'membership_plan_id' => $this->monthly->id]], paid: 5000);
    }

    protected function webhook(array $payload, ?string $secret = 'whsec_1', ?int $connectionId = null): TestResponse
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/webhooks/payments/safepay/'.($connectionId ?? $this->safepay->id), [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SFPY_SIGNATURE' => $secret ? Safepay::sign($raw, $secret) : ''], $raw);
    }

    protected function renewal(): MembershipAutoRenewal
    {
        return AutoRenewals::start($this->client, $this->monthly);
    }

    public function test_connecting_checks_the_secret_key_and_needs_an_account(): void
    {
        $this->assertSame(ConnectionStatus::Connected, $this->safepay->status);
        $this->assertSame($this->bank->id, $this->safepay->shop_account_id);
        $this->assertSame('sec_good', $this->safepay->credential('secret_key'));
        $this->assertNull(PaymentGatewayConnection::activeFor($this->shop->id), 'Safepay is not the ledger Pay button');

        Volt::test('settings.safepay')->call('edit')->set('secretKey', 'sec_bad')->call('save')->assertHasErrors('secretKey');
        Volt::test('settings.safepay')->call('edit')->set('shopAccountId', '')->call('save')->assertHasErrors('shopAccountId');
        $this->assertSame('sec_good', $this->safepay->fresh()->credential('secret_key'));

        $this->get('/settings?tab=shop-accounts')->assertOk();
    }

    public function test_the_member_link_sends_them_to_safepay_checkout_with_our_reference(): void
    {
        Volt::test('memberships.index')->call('openAutoRenew', Membership::firstOrFail()->id)->assertSee('data-auto-renew-link', false)
            ->assertSee(AutoRenewals::link($this->renewal()));
        $renewal = $this->renewal();
        $this->assertSame(1, MembershipAutoRenewal::count(), 'Opening it again keeps the same link');
        $this->assertSame(AutoRenewalStatus::Pending, $renewal->status);

        $this->get('/renew/'.$renewal->reference)->assertOk()->assertSee('Monthly')->assertSee('data-renewal-start', false);
        $redirect = $this->get('/renew/'.$renewal->reference.'/start')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://sandbox.api.getsafepay.com/checkout/auth/login?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame(['plan_monthly_1', 'passport-token-123', 'sandbox', $renewal->reference],
            [$query['plan_id'], $query['auth_token'], $query['env'], $query['reference']]);
        $this->assertStringEndsWith('/renew/'.$renewal->reference.'/done', $query['redirect_url']);

        $this->get('/renew/'.$renewal->reference.'/done')->assertOk()->assertSee('data-renewal-returned', false);
        $this->get('/renew/ar_'.str_repeat('x', 32))->assertNotFound();
    }

    public function test_each_paid_charge_is_one_renewal_bill_into_the_safepay_account(): void
    {
        $renewal = $this->renewal();
        $this->webhook(['type' => 'subscription.created', 'data' => ['id' => 'sub_9', 'reference' => $renewal->reference, 'plan_id' => 'plan_monthly_1']])
            ->assertOk()->assertJsonPath('result', 'active');
        $this->assertSame(['sub_9', AutoRenewalStatus::Active], [$renewal->fresh()->subscription_id, $renewal->fresh()->status]);

        $paid = ['type' => 'subscription.payment.succeeded', 'data' => ['subscription_id' => 'sub_9', 'transaction_id' => 'track_1']];
        $this->webhook($paid)->assertOk()->assertJsonPath('result', 'renewed');
        $this->webhook($paid)->assertOk()->assertJsonPath('result', 'duplicate');

        $this->assertSame(2, Sale::count(), 'The first bill and one renewal');
        $sale = Sale::latest('id')->first();
        $this->assertSame($this->client->id, $sale->customer_id);
        $this->assertSame(5000.0, $sale->amountPaid());
        $this->assertSame($this->bank->id, $sale->payments()->first()?->shop_account_id);
        $this->assertSame(SaleLineKind::Membership, SaleItem::where('sale_id', $sale->id)->first()->line_kind);

        $renewed = Membership::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('2026-12-10', $renewed->starts_on->toDateString(), 'Carries on after the current membership');
        $this->assertSame($sale->id, AutoRenewalCharge::firstOrFail()->sale_id);
        $this->assertNotNull($this->safepay->fresh()->last_paid_at);
    }

    public function test_failures_keep_it_charging_and_stopping_hands_back_to_the_reminder(): void
    {
        $this->travelTo('2026-12-07 08:00:00');
        $this->assertSame([$this->client->id], ServiceReminders::dueRenewals()->pluck('customer_id')->all(), 'Due a reminder before auto-renewal');
        $renewal = $this->renewal();
        $this->webhook(['type' => 'subscription.created', 'data' => ['id' => 'sub_9', 'reference' => $renewal->reference]])->assertOk();
        $this->assertSame([], ServiceReminders::dueRenewals()->pluck('customer_id')->all(), 'Safepay charges it');

        $this->webhook(['type' => 'subscription.payment.failed', 'data' => ['subscription_id' => 'sub_9', 'transaction_id' => 'track_2']])
            ->assertJsonPath('result', 'failed');
        $this->assertSame([AutoRenewalStatus::Failing, 1], [$renewal->fresh()->status, $renewal->fresh()->failed_charges]);
        $this->assertSame([], ServiceReminders::dueRenewals()->pluck('customer_id')->all(), 'Safepay is still retrying');

        $this->webhook(['type' => 'subscription.unpaid', 'data' => ['id' => 'sub_9']])->assertJsonPath('result', 'stopped');
        $this->assertSame(AutoRenewalStatus::Stopped, $renewal->fresh()->status);
        $this->assertStringContainsString('Unpaid', $renewal->fresh()->stopped_reason);
        $this->assertSame([$this->client->id], ServiceReminders::dueRenewals()->pluck('customer_id')->all());
        $this->assertSame(1, Sale::count());

        $this->get('/renew/'.$renewal->reference)->assertOk()->assertSee('data-renewal-stopped', false);
        $this->get('/renew/'.$renewal->reference.'/start')->assertOk()->assertSee('data-renewal-error', false);
        $this->assertNotSame($renewal->id, $this->renewal()->id, 'A new link after it stopped');
    }

    public function test_unsigned_or_another_shops_webhooks_change_nothing(): void
    {
        $renewal = $this->renewal();
        $event = ['type' => 'subscription.payment.succeeded', 'data' => ['reference' => $renewal->reference, 'transaction_id' => 'track_x']];

        $this->webhook($event, 'wrong')->assertStatus(401);
        $this->webhook($event, null)->assertStatus(401);

        $other = Shop::create(['name' => 'Other Gym', 'business_category' => 'gym']);
        $theirs = PaymentGatewayConnection::withoutGlobalScopes()->create(['shop_id' => $other->id, 'gateway' => PaymentGateway::Safepay,
            'credentials' => ['secret_key' => 'k', 'webhook_secret' => 'their_secret', 'environment' => 'sandbox'], 'status' => ConnectionStatus::Connected]);
        $this->webhook($event, 'their_secret', $theirs->id)->assertOk()->assertJsonPath('result', 'ignored: no renewal');

        $this->assertSame(1, Sale::count());
        $this->assertSame(AutoRenewalStatus::Pending, $renewal->fresh()->status);
    }

    public function test_the_plan_id_is_set_on_the_service_menu_and_needed_for_a_link(): void
    {
        Volt::test('service-menu.index')->call('openPlan', $this->monthly->id)->assertSet('planSafepayId', 'plan_monthly_1')
            ->set('planSafepayId', 'bad id!')->call('savePlan')->assertHasErrors('planSafepayId')
            ->set('planSafepayId', '')->call('savePlan')->assertHasNoErrors();
        $this->assertNull($this->monthly->fresh()->safepay_plan_id);

        Volt::test('memberships.index')->call('openAutoRenew', Membership::firstOrFail()->id);
        $this->assertSame(0, MembershipAutoRenewal::count());
    }

    public function test_repair_centres_have_no_auto_renewal(): void
    {
        $this->shop->update(['business_category' => 'repair_workshop']);
        // actingAs keeps the same user object, with the shop it loaded before.
        $this->owner->setRelation('shop', $this->shop->fresh());

        $this->assertFalse(AutoRenewals::isOn($this->shop->fresh()));
        $this->get('/settings?tab=shop-accounts')->assertOk()->assertDontSee('data-safepay', false);
    }
}
