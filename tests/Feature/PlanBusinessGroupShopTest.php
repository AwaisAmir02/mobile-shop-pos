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

    public function test_the_subscription_plan_dropdown_lists_the_current_plan_or_with_none_its_own_groups_plans(): void
    {
        // No universal plans since 2026-12-18 (owner): a shop gets its own kind of business's plans.
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $pro = $this->plan('Kitchen Pro', BusinessGroup::Food);
        $school = $this->plan('Campus', BusinessGroup::Education);

        // On a plan: only that plan (other plans go through the move tool).
        $onFood = $this->shopOn($food);
        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood])->viewData('plans');
        $this->assertSame([$food->id], $plans->pluck('id')->all());

        // With no plan yet: its own group's plans, never another group's.
        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $this->shopOn(null)])->viewData('plans');
        $this->assertSame([$food->id, $pro->id], $plans->pluck('id')->all());
        $this->assertNotContains($school->id, $plans->pluck('id')->all());

        $this->actingAs($this->admin())->get(route('admin.shops.show', $onFood))
            ->assertSee('<optgroup label="Food &amp; restaurants">', false)
            ->assertDontSee('<optgroup label="Universal">', false)
            ->assertSee('use “Move to another plan” below.');
    }

    public function test_a_shop_with_no_category_is_offered_only_its_current_plan(): void
    {
        $current = $this->plan('Starter');
        $this->plan('Kitchen', BusinessGroup::Food);
        $shop = $this->shopOn($current, null);

        $plans = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])->viewData('plans');

        $this->assertSame([$current->id], $plans->pluck('id')->all());
    }

    public function test_the_subscription_form_gives_a_planless_shop_its_own_groups_plan_and_never_changes_a_plan(): void
    {
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $pro = $this->plan('Kitchen Pro', BusinessGroup::Food);
        $school = $this->plan('Campus', BusinessGroup::Education);

        // With no plan: another group's plan is refused, its own group's is given.
        $shop = $this->shopOn(null);
        $page = Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop]);
        $page->set('planId', (string) $school->id)->call('saveSubscription')
            ->assertHasErrors(['planId'])
            ->assertSee('Campus · Schools &amp; academies is sold to another kind of business.', false);
        $this->assertNull($shop->fresh()->plan_id);
        $page->set('planId', (string) $food->id)->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame($food->id, $shop->fresh()->plan_id);

        // On a plan: changing it is the move tool's job, with its checks; saving with the plan kept is fine.
        $onFood = $this->shopOn($food);
        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood])
            ->set('planId', (string) $pro->id)->call('saveSubscription')
            ->assertHasErrors(['planId'])
            ->assertSee('A shop already on a plan changes plan with “Move to another plan” below');
        $this->assertSame($food->id, $onFood->fresh()->plan_id);
        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood])
            ->call('saveSubscription')->assertHasNoErrors();
        $this->assertSame($food->id, $onFood->fresh()->plan_id);

        // The move tool's own list offers the group's other plan.
        $this->assertContains($pro->id, Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $onFood->fresh()])->viewData('moveCandidates')->pluck('id')->all());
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
