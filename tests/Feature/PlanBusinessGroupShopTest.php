<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Models\Addon;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\ShopAddon;
use App\Models\User;
use App\Services\Billing\AddonService;
use App\Services\Billing\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * What a shop sees and can be given with business-type plans (pricing
 * redesign S4, 2026-12-03): the admin plan dropdown and its check, the
 * warning when a category change leaves a shop on another group's plan (D7),
 * add-ons that only unlock other groups' features hidden and refused (D8),
 * and the owner's "What's included" list scoped to the shop's kind of business.
 */
class PlanBusinessGroupShopTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Addon::query()->delete();
        Plan::query()->delete();
    }

    protected function plan(string $name, ?BusinessGroup $group = null, array $flags = [], float $price = 5000, string $interval = 'monthly'): Plan
    {
        return Plan::create([
            'business_group' => $group,
            'name' => $name,
            'price' => $price,
            'billing_interval' => $interval,
            'features' => [],
            'limits' => [],
            'feature_flags' => $flags,
            'trial_days' => 15,
            'is_active' => true,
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
            'subscription_start_date' => now()->subDays(5)->toDateString(),
        ]);
        User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        app(Entitlements::class)->syncFeatureFlags($shop);

        return $shop->fresh();
    }

    protected function owner(Shop $shop): User
    {
        return User::where('shop_id', $shop->id)->where('is_owner', true)->sole();
    }

    protected function admin(): User
    {
        return User::factory()->create(['shop_id' => null, 'is_super_admin' => true]);
    }

    protected function unlock(string $name, array $features): Addon
    {
        return Addon::create(['name' => $name, 'kind' => 'feature_unlock', 'feature_keys' => $features, 'price' => 1000, 'billing' => 'monthly'])->fresh();
    }

    public function test_the_subscription_plan_dropdown_lists_only_universal_plans_and_the_current_one(): void
    {
        $universal = $this->plan('Starter');
        $growth = $this->plan('Growth');
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $this->plan('Kitchen Pro', BusinessGroup::Food);
        $school = $this->plan('Campus', BusinessGroup::Education);

        // On a universal plan: universal plans only, not even its own group's (those go through the move tool).
        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $this->shopOn($universal)])->viewData('plans');
        $this->assertSame([$universal->id, $growth->id], $plans->pluck('id')->all());

        // On a group plan: that plan stays listed, after the universal ones; its group's other plans don't.
        $onFood = $this->shopOn($food);
        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood])->viewData('plans');
        $this->assertSame([$universal->id, $growth->id, $food->id], $plans->pluck('id')->all());
        $this->assertNotContains($school->id, $plans->pluck('id')->all());

        $this->actingAs($this->admin())->get(route('admin.shops.show', $onFood))
            ->assertSee('<optgroup label="Universal">', false)
            ->assertSee('<optgroup label="Food &amp; restaurants">', false)
            ->assertSee('To put this shop on a business-type plan, use “Move to another plan” below.');
    }

    public function test_a_shop_with_no_category_is_offered_only_universal_plans(): void
    {
        $universal = $this->plan('Starter');
        $this->plan('Kitchen', BusinessGroup::Food);
        $shop = $this->shopOn($universal, null);

        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])->viewData('plans');

        $this->assertSame([$universal->id], $plans->pluck('id')->all());
    }

    public function test_the_subscription_form_saves_universal_plans_or_the_current_one_never_a_group_plan(): void
    {
        $universal = $this->plan('Starter');
        $growth = $this->plan('Growth');
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $school = $this->plan('Campus', BusinessGroup::Education);
        $shop = $this->shopOn($universal);

        $page = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop]);

        // Not its own group's plan, and not another group's: the move tool does that, with its checks.
        foreach ([$food, $school] as $groupPlan) {
            $page->set('planId', (string) $groupPlan->id)->call('saveSubscription')
                ->assertHasErrors(['planId'])
                ->assertSee('Business-type plans are given with “Move to another plan” below, which keeps the shop’s price and checks open invoices first.');
            $this->assertSame($universal->id, $shop->fresh()->plan_id);
        }

        $page->set('planId', (string) $growth->id)->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame($growth->id, $shop->fresh()->plan_id);

        // A shop already on a group plan can still save its form with that plan kept.
        $onFood = $this->shopOn($food);
        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood])
            ->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame($food->id, $onFood->fresh()->plan_id);

        // The move tool's own list is unchanged: it still offers the group plan.
        $this->assertContains($food->id, Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop->fresh()])->viewData('moveCandidates')->pluck('id')->all());
    }

    public function test_a_category_change_to_another_group_keeps_the_plan_and_billing_and_flags_it(): void
    {
        $food = $this->plan('Kitchen', BusinessGroup::Food, ['online_store' => true, 'couriers' => true], 3000);
        $this->plan('Campus', BusinessGroup::Education);
        $shop = $this->shopOn($food, 'restaurant', ['custom_plan_price' => 2500]);
        $before = [$shop->plan_id, $shop->planPrice(), (bool) $shop->online_store_enabled, (bool) $shop->couriers_enabled];

        $this->assertTrue($shop->planFitsBusiness());

        $page = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])
            ->set('businessCategory', 'school')
            ->call('saveInfo')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Shop information updated. Its plan, Kitchen · Food & restaurants, is sold to another kind of business. Nothing about its billing changed; see Subscription & Billing to move it.');

        $shop = $shop->fresh();
        $this->assertSame('school', $shop->business_category->value);
        $this->assertSame($before, [$shop->plan_id, $shop->planPrice(), (bool) $shop->online_store_enabled, (bool) $shop->couriers_enabled]);
        $this->assertFalse($shop->planFitsBusiness());

        // The mismatched plan stays listed and can be saved again; another subscription edit doesn't trip the check.
        $page->assertSee('data-plan-mismatch', false)->assertSee('Plan doesn’t match business type');
        $this->assertContains($food->id, $page->viewData('plans')->pluck('id')->all());
        $page->set('planId', (string) $food->id)->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame($food->id, $shop->fresh()->plan_id);
    }

    public function test_a_category_change_inside_the_group_or_on_a_universal_plan_has_no_warning(): void
    {
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $universal = $this->plan('Starter');

        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $this->shopOn($food, 'restaurant')])
            ->set('businessCategory', 'bakery')->call('saveInfo')
            ->assertDispatched('toast', message: 'Shop information updated.')
            ->assertDontSee('data-plan-mismatch', false);

        $other = $this->shopOn($universal, 'restaurant');
        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $other])
            ->set('businessCategory', 'school')->call('saveInfo')
            ->assertDispatched('toast', message: 'Shop information updated.');
        $this->assertTrue($other->fresh()->planFitsBusiness());
    }

    public function test_add_ons_that_only_unlock_other_groups_features_are_not_offered(): void
    {
        // A product limit, or the pack would be hidden as adding nothing.
        $universal = tap($this->plan('Starter'))->update(['limits' => ['products' => 500]]);
        $results = $this->unlock('Result alerts', ['result_alerts']);
        $store = $this->unlock('Online store', ['online_store']);
        $bundle = $this->unlock('Store + results', ['online_store', 'result_alerts']);
        $payroll = $this->unlock('Payroll', ['payroll']);
        $pack = Addon::create(['name' => 'Extra 500 products', 'kind' => 'limit_pack', 'limit_key' => 'products', 'quantity' => 500, 'price' => 1000, 'billing' => 'one_off']);

        $catalogue = fn (Shop $shop) => Livewire::actingAs($this->owner($shop))->test('billing.index')->viewData('catalogue')->pluck('id')->sort()->values()->all();

        $restaurant = $this->shopOn($universal, 'restaurant');
        $this->assertEqualsCanonicalizing([$store->id, $bundle->id, $payroll->id, $pack->id], $catalogue($restaurant));

        $school = $this->shopOn($universal, 'school');
        $this->assertEqualsCanonicalizing([$results->id, $bundle->id, $payroll->id, $pack->id], $catalogue($school));

        // A shop with no category was always offered everything.
        $legacy = $this->shopOn($universal, null);
        $this->assertEqualsCanonicalizing([$results->id, $store->id, $bundle->id, $payroll->id, $pack->id], $catalogue($legacy));
    }

    public function test_buying_an_add_on_for_another_kind_of_business_is_refused_on_manual_and_automatic_billing(): void
    {
        $universal = $this->plan('Starter');
        $results = $this->unlock('Result alerts', ['result_alerts']);
        $manual = $this->shopOn($universal, 'restaurant');
        $auto = $this->shopOn($universal, 'restaurant', ['auto_billing' => true, 'trial_ends_at' => now()->addDays(10)]);

        foreach ([$manual, $auto] as $shop) {
            try {
                app(AddonService::class)->purchase($shop, $results, $this->owner($shop)->id);
                $this->fail('The add-on should have been refused.');
            } catch (RuntimeException $e) {
                $this->assertSame('This add-on isn’t available for your kind of business.', $e->getMessage());
            }
        }

        Livewire::actingAs($this->owner($manual))->test('billing.index')->call('buyAddon', $results->id)
            ->assertDispatched('toast', message: 'This add-on isn’t available for your kind of business.');

        $this->assertSame(0, ShopAddon::count());
        $this->assertFalse((bool) $manual->fresh()->result_alerts_enabled);

        // The same add-on still sells to a school.
        $school = $this->shopOn($universal, 'school');
        app(AddonService::class)->purchase($school, $results, $this->owner($school)->id);
        $this->assertSame(1, ShopAddon::count());
    }

    public function test_whats_included_lists_only_this_kind_of_business_and_anything_switched_on(): void
    {
        $universal = $this->plan('Starter', null, ['online_store' => true, 'result_alerts' => false, 'services' => false]);
        $features = fn (Shop $shop) => collect(Livewire::actingAs($this->owner($shop))->test('billing.index')->viewData('features'))->map(fn (array $row) => $row['key'])->all();

        $restaurant = $this->shopOn($universal, 'restaurant');
        $listed = $features($restaurant);
        $this->assertContains(FeatureKey::OnlineStore, $listed);
        $this->assertContains(FeatureKey::Payroll, $listed);
        $this->assertNotContains(FeatureKey::ResultAlerts, $listed);
        $this->assertNotContains(FeatureKey::Services, $listed);
        // Features no plan controls are always listed.
        $this->assertContains(FeatureKey::Variants, $listed);

        // Switched on for this shop anyway (by HisabOKitab here): listed, so nothing on is ever hidden.
        app(Entitlements::class)->setFeatureOverride($restaurant, FeatureKey::ResultAlerts, true);
        $this->assertContains(FeatureKey::ResultAlerts, $features($restaurant->fresh()));

        $school = $this->shopOn($universal, 'school');
        $this->assertContains(FeatureKey::ResultAlerts, $features($school));
        $this->assertNotContains(FeatureKey::Couriers, $features($school));

        // No category: the full list, as before.
        $this->assertCount(count(FeatureKey::cases()), $features($this->shopOn($universal, null)));
    }
}
