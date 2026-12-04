<?php

namespace Tests\Feature;

use App\Models\Addon;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\BillingCycle;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PlanChangeService;
use App\Services\Billing\SubscriptionPaymentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A price agreed with one shop for its plan (shops.custom_plan_price), set on
 * the admin shop page beside the usage-limit overrides: blank charges the
 * plan's price, a number replaces it on that shop's plan invoices only.
 */
class CustomPlanPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Addon::query()->delete();
        $this->travelTo(Carbon::parse('2026-11-11 10:00:00'));
    }

    protected function plan(string $name = 'Starter', float $price = 4500, string $interval = 'monthly'): Plan
    {
        return Plan::create(['name' => $name, 'price' => $price, 'billing_interval' => $interval, 'features' => [], 'limits' => [], 'feature_flags' => [], 'trial_days' => 15, 'is_active' => true]);
    }

    /** An automatic-billing shop paid up for the month starting 1 Nov. */
    protected function paidShop(Plan $plan, array $attributes = []): Shop
    {
        $shop = Shop::create($attributes + ['name' => 'Ali Mobiles', 'plan_id' => $plan->id, 'plan_type' => $plan->billing_interval->value, 'subscription_status' => 'active', 'subscription_start_date' => '2026-11-01', 'auto_billing' => true]);
        User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);

        return $shop->fresh();
    }

    protected function renewalInvoice(Shop $shop): SubscriptionInvoice
    {
        $this->travelTo(Carbon::parse('2026-11-29 08:00'));
        app(BillingCycle::class)->openPayment($shop->fresh());

        return SubscriptionInvoice::where('shop_id', $shop->id)->latest('id')->firstOrFail();
    }

    protected function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true, 'shop_id' => null]);
    }

    public function test_a_shop_without_a_custom_price_pays_the_plans_listed_price(): void
    {
        $shop = $this->paidShop($this->plan());

        $this->assertNull($shop->custom_plan_price);
        $this->assertSame(4500.0, $shop->planPrice());
        $this->assertSame('4500.00', $this->renewalInvoice($shop)->total);
    }

    public function test_the_renewal_invoice_uses_the_custom_price_and_other_shops_on_the_plan_are_untouched(): void
    {
        $plan = $this->plan();
        $custom = $this->paidShop($plan, ['custom_plan_price' => 3000]);
        $other = $this->paidShop($plan, ['name' => 'Other Shop']);

        $invoice = $this->renewalInvoice($custom);
        $this->assertSame('3000.00', $invoice->total);
        $this->assertEquals([['kind' => 'plan', 'label' => 'Starter plan, 01 Dec – 31 Dec 2026', 'amount' => 3000]], $invoice->items);

        $this->assertSame('4500.00', $this->renewalInvoice($other)->total);
        $this->assertSame('4500.00', $plan->fresh()->price, 'The plan itself keeps its price.');
    }

    public function test_the_first_payment_after_a_trial_uses_the_custom_price(): void
    {
        $plan = $this->plan();
        [$shop] = app(SubscriptionPaymentService::class)->register(
            $plan,
            ['name' => 'Ali Mobiles', 'phone' => '+923001234567', 'email' => 'ali@example.pk'],
            ['name' => 'Ali Raza', 'email' => 'ali@example.pk', 'password' => 'secret-pass-1'],
            emailVerified: true,
        );

        // Signup opens the first invoice at the listed price; set the custom
        // price before it exists to see the first payment take it.
        SubscriptionPayment::query()->delete();
        SubscriptionInvoice::query()->delete();
        $shop->update(['custom_plan_price' => 2500]);

        app(BillingCycle::class)->openPayment($shop->fresh());

        $invoice = SubscriptionInvoice::where('shop_id', $shop->id)->sole();
        $this->assertSame('Starter plan — first payment', $invoice->notes);
        $this->assertSame('2500.00', $invoice->total);
    }

    public function test_the_custom_price_is_per_plan_period_so_a_yearly_plan_is_billed_it_once_a_year(): void
    {
        $shop = $this->paidShop($this->plan('Yearly', 45000, 'yearly'), ['custom_plan_price' => 40000]);

        $lines = app(BillingCycle::class)->linesFor($shop, Carbon::parse('2027-11-01'), 12);

        $this->assertSame(40000.0, $lines[0]['amount']);
    }

    public function test_the_admin_sets_and_clears_the_custom_price_like_a_limit_override(): void
    {
        $plan = $this->plan();
        $shop = $this->paidShop($plan);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.show', ['shop' => $shop])
            ->assertSet('customPlanPrice', '')
            ->assertSee('Custom price')
            ->assertSee('Plan: Rs 4,500 / month')
            ->set('customPlanPrice', '3000')
            ->call('saveSubscription')
            ->assertHasNoErrors();

        $this->assertSame('3000.00', $shop->fresh()->custom_plan_price);
        $this->assertSame(3000.0, $shop->fresh()->planPrice());

        Livewire::test('admin.shops.show', ['shop' => $shop->fresh()])
            ->assertSet('customPlanPrice', '3000')
            ->set('customPlanPrice', '')
            ->call('saveSubscription')
            ->assertHasNoErrors();

        $this->assertNull($shop->fresh()->custom_plan_price);
        $this->assertSame('4500.00', $this->renewalInvoice($shop)->total, 'Cleared, the next invoice is back at the plan price.');
    }

    public function test_a_negative_or_non_numeric_custom_price_is_refused(): void
    {
        $shop = $this->paidShop($this->plan());
        $this->actingAs($this->admin());

        foreach (['-1', 'abc'] as $bad) {
            Livewire::test('admin.shops.show', ['shop' => $shop])
                ->set('customPlanPrice', $bad)
                ->call('saveSubscription')
                ->assertHasErrors('customPlanPrice');
        }

        $this->assertNull($shop->fresh()->custom_plan_price);
    }

    public function test_an_invoice_already_open_keeps_its_amount_and_the_next_one_takes_the_change(): void
    {
        $shop = $this->paidShop($this->plan());
        $open = $this->renewalInvoice($shop);
        $shop->update(['custom_plan_price' => 3000]);

        app(BillingCycle::class)->openPayment($shop->fresh());

        $this->assertSame('4500.00', $open->fresh()->total);
        $this->assertSame(1, SubscriptionInvoice::where('shop_id', $shop->id)->count(), 'No second invoice for the same period.');
    }

    public function test_the_owner_sees_their_own_price_on_plan_and_usage(): void
    {
        $shop = $this->paidShop($this->plan(), ['custom_plan_price' => 3000]);
        $owner = User::where('shop_id', $shop->id)->sole();

        $this->actingAs($owner)->get(route('billing.index'))->assertOk()->assertSee('Rs 3,000 / month');
    }

    /** Self-serve signup on Starter: the first-payment invoice is opened at signup, at the plan's listed price. */
    protected function signedUpShop(Plan $plan): Shop
    {
        [$shop] = app(SubscriptionPaymentService::class)->register(
            $plan,
            ['name' => 'Techlinks', 'phone' => '+923001234567', 'email' => 'tl@example.pk'],
            ['name' => 'Ali Raza', 'email' => 'tl@example.pk', 'password' => 'secret-pass-1'],
            emailVerified: true,
        );

        return $shop->fresh();
    }

    /** The live case (HOK-2026-0003): signup invoice open at Rs 4,500, then the admin agrees Rs 5,000. */
    public function test_setting_a_custom_price_reprices_the_signup_invoice_still_waiting_for_payment(): void
    {
        $shop = $this->signedUpShop($this->plan());
        $invoice = SubscriptionInvoice::where('shop_id', $shop->id)->sole();
        $this->assertSame('4500.00', $invoice->total);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.show', ['shop' => $shop])
            ->set('customPlanPrice', '5000')
            ->call('saveSubscription')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success', message: 'Subscription updated. Invoice '.$invoice->invoice_number.' is now Rs 5,000.00.')
            ->assertDispatched('billing-records-changed');

        $invoice->refresh();
        $this->assertSame('5000.00', $invoice->amount);
        $this->assertSame('5000.00', $invoice->total);
        $this->assertSame(5000.0, (float) $invoice->items[0]['amount']);
        $this->assertSame('plan', $invoice->items[0]['kind']);
        $this->assertStringStartsWith('Starter plan, ', $invoice->items[0]['label'], 'The line keeps its label; only the price changes.');
        $this->assertSame('5000.00', SubscriptionPayment::where('subscription_invoice_id', $invoice->id)->sole()->amount, 'The payment the shop is asked for follows the invoice.');
        $this->assertSame(1, SubscriptionInvoice::where('shop_id', $shop->id)->count());
    }

    public function test_an_open_renewal_is_repriced_and_clearing_the_price_puts_it_back_but_paid_invoices_never_change(): void
    {
        $shop = $this->paidShop($this->plan());
        $paid = app(\App\Services\SubscriptionBillingService::class)->create($shop, ['period_start' => '2026-11-01', 'months' => 1, 'amount' => 4500], null, '2026-11-01');
        $open = $this->renewalInvoice($shop);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.show', ['shop' => $shop->fresh()])->set('customPlanPrice', '3000')->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame('3000.00', $open->fresh()->total);

        Livewire::test('admin.shops.show', ['shop' => $shop->fresh()])->set('customPlanPrice', '')->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame('4500.00', $open->fresh()->total, 'Cleared, the open invoice is back at the plan price.');

        $this->assertSame('4500.00', $paid->fresh()->total);
        $this->assertTrue($paid->fresh()->isPaid());
    }

    public function test_saving_the_form_without_changing_the_price_leaves_the_open_invoice_alone(): void
    {
        $shop = $this->signedUpShop($this->plan());
        $invoice = SubscriptionInvoice::where('shop_id', $shop->id)->sole();
        $invoice->update(['amount' => 4000, 'total' => 4000]); // a hand-made correction the admin made earlier
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.show', ['shop' => $shop])->call('saveSubscription')->assertHasNoErrors()->assertNotDispatched('billing-records-changed');

        $this->assertSame('4000.00', $invoice->fresh()->total);
    }

    public function test_an_invoice_the_shop_has_already_sent_a_payment_for_is_not_repriced_and_the_admin_is_told(): void
    {
        $shop = $this->signedUpShop($this->plan());
        $payment = SubscriptionPayment::where('shop_id', $shop->id)->sole();
        app(SubscriptionPaymentService::class)->submitProof($payment, 'TRX-123', null);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.show', ['shop' => $shop])
            ->set('customPlanPrice', '5000')
            ->call('saveSubscription')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'error');

        $this->assertSame('5000.00', $shop->fresh()->custom_plan_price, 'The price is still saved for the invoices after this one.');
        $this->assertSame('4500.00', $payment->invoice->fresh()->total);
        $this->assertSame('4500.00', $payment->fresh()->amount);
    }

    public function test_a_plan_change_invoice_has_no_plan_line_and_is_never_repriced(): void
    {
        $starter = $this->plan();
        $growth = $this->plan('Growth', 9000);
        $shop = $this->paidShop($starter);
        app(Entitlements::class)->syncFeatureFlags($shop);
        $payment = app(PlanChangeService::class)->request($shop->fresh(), $growth, User::where('shop_id', $shop->id)->sole()->id);

        $shop->update(['custom_plan_price' => 3000]);

        $this->assertNull(app(BillingCycle::class)->repriceOpenInvoice($shop->fresh()));
        $this->assertSame('9000.00', $payment->invoice->fresh()->total);
    }

    public function test_a_manual_billing_record_starts_at_the_shops_custom_price(): void
    {
        $shop = $this->paidShop($this->plan(), ['custom_plan_price' => 5000, 'auto_billing' => false]);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.billing', ['shopId' => $shop->id])
            ->call('openCreate')
            ->assertSet('amount', '5000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('5000.00', SubscriptionInvoice::where('shop_id', $shop->id)->sole()->total);
    }

    public function test_a_manual_billing_record_starts_at_the_plan_price_without_a_custom_one(): void
    {
        $shop = $this->paidShop($this->plan(), ['auto_billing' => false]);
        $this->actingAs($this->admin());

        Livewire::test('admin.shops.billing', ['shopId' => $shop->id])->call('openCreate')->assertSet('amount', '4500');
    }

    public function test_changing_plan_ends_the_custom_price_and_the_new_plan_is_billed_at_its_own_price(): void
    {
        $starter = $this->plan();
        $growth = $this->plan('Growth', 9000);
        $shop = $this->paidShop($starter, ['custom_plan_price' => 3000]);
        app(Entitlements::class)->syncFeatureFlags($shop);
        $owner = User::where('shop_id', $shop->id)->sole();

        $payment = app(PlanChangeService::class)->request($shop->fresh(), $growth, $owner->id);
        $this->assertSame('9000.00', $payment->invoice->total);

        app(SubscriptionPaymentService::class)->confirm($payment, $this->admin()->id);

        $shop->refresh();
        $this->assertSame($growth->id, $shop->plan_id);
        $this->assertNull($shop->custom_plan_price);
        $this->assertSame(9000.0, $shop->planPrice());
    }
}
