<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Models\Addon;
use App\Models\Plan;
use App\Models\PlanMove;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\Billing\BillingCycle;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PlanChangeService;
use App\Services\Billing\PlanMoveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * The admin move tool (pricing redesign S5, owner decision D5, 2026-12-02):
 * one shop at a time onto another plan of its own kind of business. Since
 * 2026-12-18 every plan belongs to one group, so the shops to move are those
 * left on another group's plan (here a restaurant on a Retail plan).
 * Features and limits change at once; no invoice, the period carries on, and
 * by default the shop keeps paying what it pays now.
 */
class PlanMoveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Addon::query()->delete();
        Plan::query()->delete();
        $this->travelTo(Carbon::parse('2026-11-11 10:00:00'));
    }

    protected function plan(string $name, ?BusinessGroup $group = null, float $price = 5000, array $flags = [], array $limits = [], array $attributes = []): Plan
    {
        return Plan::create($attributes + [
            'business_group' => $group,
            'name' => $name,
            'price' => $price,
            'billing_interval' => 'monthly',
            'features' => [],
            'limits' => $limits,
            'feature_flags' => $flags,
            'trial_days' => 15,
            'is_active' => true,
            'sort_order' => Plan::where('business_group', $group?->value)->max('sort_order') + 1,
        ]);
    }

    protected function shopOn(?Plan $plan, ?string $category = 'restaurant', array $attributes = []): Shop
    {
        $shop = Shop::create($attributes + [
            'name' => 'Shop '.uniqid(),
            'business_category' => $category,
            'plan_id' => $plan?->id,
            'plan_type' => 'monthly',
            'subscription_status' => 'active',
            'subscription_start_date' => '2026-11-01',
        ]);
        User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        app(Entitlements::class)->syncFeatureFlags($shop);

        return $shop->fresh();
    }

    protected function admin(): User
    {
        return User::factory()->create(['shop_id' => null, 'is_super_admin' => true]);
    }

    protected function moves(): PlanMoveService
    {
        return app(PlanMoveService::class);
    }

    /** What billing gives the shop, and when. */
    protected function state(Shop $shop): array
    {
        $shop = $shop->fresh();

        return [
            'plan_id' => $shop->plan_id,
            'price' => $shop->planPrice(),
            'plan_type' => $shop->plan_type->value,
            'start' => $shop->subscription_start_date->toDateString(),
            'status' => $shop->subscription_status->value,
            'trial' => $shop->trial_ends_at?->toDateTimeString(),
            'features' => collect(FeatureKey::cases())->mapWithKeys(fn (FeatureKey $f) => [$f->value => (bool) $shop->{$f->column()}])->all(),
        ];
    }

    protected function staff(Shop $shop, int $count): void
    {
        User::factory()->count($count)->create(['shop_id' => $shop->id, 'is_owner' => false, 'is_active' => true]);
    }

    public function test_the_suggestion_is_the_nearest_price_the_shop_fits_without_losing_anything(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, ['online_store' => true], ['staff_users' => 10]);
        $this->plan('Kitchen Lite', BusinessGroup::Food, 9000, ['online_store' => false], ['staff_users' => 10]);
        $this->plan('Kitchen Small', BusinessGroup::Food, 9400, ['online_store' => true], ['staff_users' => 2]);
        $fits = $this->plan('Kitchen Pro', BusinessGroup::Food, 8000, ['online_store' => true], ['staff_users' => 10]);
        $this->plan('Kitchen Max', BusinessGroup::Food, 15000, ['online_store' => true], ['staff_users' => 20]);
        $this->plan('Kitchen Draft', BusinessGroup::Food, 9500, ['online_store' => true], ['staff_users' => 10], ['is_active' => false]);
        $shop = $this->shopOn($retail);
        $this->staff($shop, 4);

        // Lite loses the online store, Small is over the staff limit, the hidden draft is never suggested.
        $this->assertSame($fits->id, $this->moves()->suggest($shop)?->id);
        $this->assertSame('Plan doesn’t match business type', $this->moves()->reason($shop));
    }

    public function test_nothing_is_suggested_or_flagged_when_the_shop_is_where_it_should_be(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food);
        $this->plan('School Draft', BusinessGroup::Education, 3000, [], [], ['is_active' => false]);

        // On its own group's plan already.
        $own = $this->shopOn($kitchen);
        $this->assertNull($this->moves()->reason($own));
        $this->assertNull($this->moves()->suggest($own));

        // Its group has no plans on sale yet (only a hidden draft): flagged, but nothing to suggest.
        $school = $this->shopOn($retail, 'school');
        $this->assertSame('Plan doesn’t match business type', $this->moves()->reason($school));
        $this->assertNull($this->moves()->suggest($school));

        // Not on a plan at all: never governed, never moved.
        $manual = $this->shopOn(null);
        $this->assertNull($this->moves()->reason($manual));
        $this->assertTrue($this->moves()->candidates($manual)->isEmpty());
    }

    public function test_a_shop_left_on_another_groups_plan_is_flagged_and_offered_only_its_own_groups_plans(): void
    {
        $this->plan('Business', BusinessGroup::Retail, 9500);
        $campus = $this->plan('Campus', BusinessGroup::Education, 3500);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);
        $shop = $this->shopOn($kitchen);
        $shop->update(['business_category' => 'school']);
        $shop = $shop->fresh();

        $this->assertSame('Plan doesn’t match business type', $this->moves()->reason($shop));
        $this->assertSame($campus->id, $this->moves()->suggest($shop)?->id);
        $this->assertSame([$campus->id], $this->moves()->candidates($shop)->pluck('id')->all());
    }

    public function test_a_move_switches_plan_and_features_now_with_no_invoice_the_period_unchanged_and_the_price_kept(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, ['online_store' => false, 'result_alerts' => true, 'payroll' => true]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000, ['online_store' => true, 'payroll' => false]);
        $shop = $this->shopOn($retail);
        $neighbour = $this->shopOn($retail);
        $before = $this->state($shop);
        $neighbourBefore = $this->state($neighbour);
        $admin = $this->admin();

        $move = $this->moves()->move($shop, $kitchen, true, $admin);

        $after = $this->state($shop);
        $this->assertSame($kitchen->id, $after['plan_id']);
        $this->assertSame(9500.0, $after['price']);
        $this->assertSame(9500.0, (float) $shop->fresh()->custom_plan_price);
        $this->assertSame([$before['plan_type'], $before['start'], $before['status'], $before['trial']], [$after['plan_type'], $after['start'], $after['status'], $after['trial']]);
        $this->assertTrue($after['features']['online_store']);
        $this->assertFalse($after['features']['payroll']);
        // Result alerts aren't a food plan's to say (D2): the shop's switch stays.
        $this->assertSame($before['features']['result_alerts'], $after['features']['result_alerts']);

        $this->assertSame(0, SubscriptionInvoice::count());
        $this->assertSame(0, SubscriptionPayment::count());
        $this->assertSame($neighbourBefore, $this->state($neighbour));

        $this->assertSame([$shop->id, $retail->id, 'Business · Shops (Retail)', $kitchen->id, 'Kitchen · Food & restaurants', 9500.0, 9500.0, true, $admin->id], [
            $move->shop_id, $move->from_plan_id, $move->from_plan_name, $move->to_plan_id, $move->to_plan_name, (float) $move->old_price, (float) $move->new_price, $move->kept_price, $move->moved_by,
        ]);
    }

    public function test_unticking_keep_price_charges_the_new_plans_price_and_a_negotiated_price_is_what_is_kept(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000);

        $plain = $this->shopOn($retail);
        $this->moves()->move($plain, $kitchen, false, $this->admin());
        $this->assertNull($plain->fresh()->custom_plan_price);
        $this->assertSame(6000.0, $plain->fresh()->planPrice());

        $deal = $this->shopOn($retail, 'restaurant', ['custom_plan_price' => 7000]);
        $this->moves()->move($deal, $kitchen, true, $this->admin());
        $this->assertSame(7000.0, $deal->fresh()->planPrice());
    }

    public function test_the_next_renewal_invoice_after_a_move_is_at_the_kept_price(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000);
        $shop = $this->shopOn($retail, 'restaurant', ['auto_billing' => true]);

        $this->moves()->move($shop, $kitchen, true, $this->admin());

        $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
        $payment = app(BillingCycle::class)->openPayment($shop->fresh());

        $this->assertNotNull($payment);
        $this->assertSame(9500.0, (float) $payment->invoice->total);
        $this->assertSame($kitchen->id, $shop->fresh()->plan_id);
    }

    public function test_a_move_is_refused_with_an_open_payment_an_unpaid_invoice_another_interval_or_another_groups_plan(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500);
        $other = $this->plan('Growth', BusinessGroup::Retail, 12000); // an owner switches within their plan's own group
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000);
        $yearly = $this->plan('Kitchen Year', BusinessGroup::Food, 60000, [], [], ['billing_interval' => 'yearly']);
        $school = $this->plan('Campus', BusinessGroup::Education, 3000);

        $paying = $this->shopOn($retail);
        app(PlanChangeService::class)->request($paying, $other, null);
        $this->assertStringStartsWith('This shop has a payment open.', $this->moves()->refusal($paying, $kitchen));

        $owing = $this->shopOn($retail);
        SubscriptionInvoice::create(['shop_id' => $owing->id, 'invoice_number' => 'INV-TEST-1', 'plan_type' => 'monthly', 'period_start' => '2026-12-01', 'months' => 1, 'period_end' => '2026-12-31', 'amount' => 9500, 'discount' => 0, 'total' => 9500, 'status' => 'unpaid']);
        $this->assertStringStartsWith('Invoice INV-TEST-1 is unpaid', $this->moves()->refusal($owing, $kitchen));

        $shop = $this->shopOn($retail);
        $this->assertStringContainsString('is billed yearly but this shop pays monthly', $this->moves()->refusal($shop, $yearly));
        $this->assertSame('Campus · Schools & academies is sold to another kind of business.', $this->moves()->refusal($shop, $school));
        $this->assertSame('This shop is already on Business.', $this->moves()->refusal($shop, $retail));
        $this->assertNull($this->moves()->refusal($shop, $kitchen));

        foreach ([[$paying, $kitchen], [$owing, $kitchen], [$shop, $school]] as [$refused, $plan]) {
            $before = $this->state($refused);

            try {
                $this->moves()->move($refused, $plan, true, $this->admin());
                $this->fail('The move should have been refused.');
            } catch (RuntimeException) {
                $this->assertSame($before, $this->state($refused));
            }
        }

        $this->assertSame(0, PlanMove::count());
    }

    public function test_a_move_is_refused_when_the_shop_uses_more_than_the_new_plan_allows(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, [], ['staff_users' => 10]);
        $small = $this->plan('Kitchen Small', BusinessGroup::Food, 3000, [], ['staff_users' => 2]);
        $shop = $this->shopOn($retail);
        $this->staff($shop, 4);

        $this->assertSame('Kitchen Small allows fewer than this shop uses: 4 staff users against 2. Raise the shop’s limit under Subscription, or pick a bigger plan.', $this->moves()->refusal($shop, $small));

        // A limit raised for this shop counts, as it does after the move.
        $shop->update(['limit_overrides' => ['staff_users' => 5]]);
        $this->assertNull($this->moves()->refusal($shop->fresh(), $small));
    }

    public function test_the_comparison_shows_price_limits_and_features_now_and_after(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, ['online_store' => false, 'payroll' => true, 'result_alerts' => false], ['products' => 1000, 'staff_users' => 5]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000, ['online_store' => true, 'payroll' => false], ['products' => 300, 'staff_users' => 5]);
        $shop = $this->shopOn($retail);

        $comparison = $this->moves()->comparison($shop, $kitchen);

        $this->assertSame(['now' => 9500.0, 'kept' => 9500.0, 'plan' => 6000.0], $comparison['price']);
        $products = collect($comparison['limits'])->firstWhere('key.value', 'products');
        $this->assertSame([1000, 300, 0], [$products['now'], $products['after'], $products['used']]);
        $features = collect($comparison['features'])->mapWithKeys(fn (array $row) => [$row['key']->value => [$row['now'], $row['after']]]);
        $this->assertSame([false, true], $features['online_store']);
        $this->assertSame([true, false], $features['payroll']);
        $this->assertFalse($features->has('result_alerts'));
        $this->assertSame([FeatureKey::Payroll], $this->moves()->lostFeatures($shop, $kitchen));
    }

    public function test_the_admin_moves_one_shop_from_its_page_after_seeing_the_comparison(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, ['online_store' => false]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000, ['online_store' => true]);
        $shop = $this->shopOn($retail);
        $shop->update(['name' => 'Ali Biryani']);

        $page = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop->fresh()])
            ->assertSet('movePlanId', (string) $kitchen->id)
            ->assertSet('keepPrice', true)
            ->assertSee('data-move-comparison', false)
            ->assertSee('Kitchen — Rs 6,000 / month · suggested')
            ->assertSee('Rs 9,500.00 (kept)')
            ->assertSee('Move Ali Biryani');

        $page->set('keepPrice', false)->assertSee('Rs 6,000.00')->set('keepPrice', true);

        $page->call('moveShop')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Ali Biryani moved to Kitchen · Food & restaurants. No invoice was made; it pays Rs 9,500.00 from its next renewal.')
            ->assertSet('planId', (string) $kitchen->id)
            ->assertSet('customPlanPrice', '9500')
            ->assertSet('movePlanId', '')
            ->assertSee('data-move-history', false);

        $this->assertSame($kitchen->id, $shop->fresh()->plan_id);
        $this->assertTrue((bool) $shop->fresh()->online_store_enabled);
        $this->assertSame(1, PlanMove::count());

        // Saving the Subscription form afterwards keeps the new plan and price.
        $page->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame([$kitchen->id, 9500.0], [$shop->fresh()->plan_id, $shop->fresh()->planPrice()]);
    }

    public function test_the_page_shows_why_a_move_is_refused_and_has_no_move_button(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500, [], ['staff_users' => 10]);
        $small = $this->plan('Kitchen Small', BusinessGroup::Food, 3000, [], ['staff_users' => 2]);
        $shop = $this->shopOn($retail);
        $this->staff($shop, 4);

        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])
            ->set('movePlanId', (string) $small->id)
            ->assertSee('data-move-refusal', false)
            ->assertDontSee('wire:click="moveShop"', false)
            ->call('moveShop')
            ->assertDispatched('toast', message: 'Kitchen Small allows fewer than this shop uses: 4 staff users against 2. Raise the shop’s limit under Subscription, or pick a bigger plan.');

        $this->assertSame($retail->id, $shop->fresh()->plan_id);
    }

    public function test_the_plan_moves_page_lists_shops_to_review_and_recent_moves(): void
    {
        $retail = $this->plan('Business', BusinessGroup::Retail, 9500);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 6000);
        $this->plan('School Draft', BusinessGroup::Education, 3000, [], [], ['is_active' => false]);

        $onRetail = $this->shopOn($retail, 'restaurant', ['name' => 'Ali Biryani']);
        $mismatched = $this->shopOn($kitchen, 'restaurant', ['name' => 'Bright School']);
        $mismatched->update(['business_category' => 'school']);
        $settled = $this->shopOn($kitchen, 'bakery', ['name' => 'Sweet Bakery']);
        $noGroupPlans = $this->shopOn($retail, 'school', ['name' => 'Iqra Academy']);
        $manual = $this->shopOn(null, 'restaurant', ['name' => 'Manual Cafe']);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.plan-moves'))->assertOk()
            ->assertSee('data-review-shop="'.$onRetail->id.'"', false)
            ->assertSee('data-review-shop="'.$mismatched->id.'"', false)
            ->assertDontSee('data-review-shop="'.$settled->id.'"', false)
            ->assertSee('data-review-shop="'.$noGroupPlans->id.'"', false)
            ->assertDontSee('data-review-shop="'.$manual->id.'"', false)
            ->assertSee('Plan doesn’t match business type')
            ->assertSee('Kitchen · Food &amp; restaurants · Rs 6,000', false)
            ->assertSee('No moves yet');

        $this->moves()->move($onRetail, $kitchen, true, $admin);

        $this->actingAs($admin)->get(route('admin.plan-moves'))
            ->assertDontSee('data-review-shop="'.$onRetail->id.'"', false)
            ->assertSee('Business · Shops (Retail)')
            ->assertSee('Rs 9,500.00 → Rs 9,500.00 (kept)');

        $this->actingAs($this->shopOwner($settled))->get(route('admin.plan-moves'))->assertForbidden();
    }

    protected function shopOwner(Shop $shop): User
    {
        return User::where('shop_id', $shop->id)->where('is_owner', true)->sole();
    }
}
