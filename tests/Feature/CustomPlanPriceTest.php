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
