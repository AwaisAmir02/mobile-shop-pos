<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin Plans editor with business-type plans (pricing redesign S2,
 * 2026-12-02): the group is picked first, the form lists only that group's
 * features and limits, the list is split by group, and a plan's group is
 * fixed once shops are on it.
 */
class PlanBusinessGroupEditorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Plan::query()->delete();
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'shop_id' => null]));
    }

    protected function plan(string $name, ?BusinessGroup $group = null, array $attributes = []): Plan
    {
        return Plan::create($attributes + [
            'business_group' => $group,
            'name' => $name,
            'price' => 5000,
            'billing_interval' => 'monthly',
            'features' => [],
            'limits' => [],
            'feature_flags' => [],
            'trial_days' => 15,
            'is_active' => true,
            'sort_order' => Plan::forGroup($group)->max('sort_order') + 1,
        ]);
    }

    protected function shopOn(Plan $plan, string $category = 'restaurant'): Shop
    {
        return Shop::create(['name' => 'Shop '.uniqid(), 'business_category' => $category, 'plan_id' => $plan->id, 'plan_type' => 'monthly', 'subscription_status' => 'active', 'subscription_start_date' => now()->toDateString()]);
    }

    public function test_creating_a_group_plan_lists_only_that_groups_features_and_saves_it_hidden(): void
    {
        $component = Livewire::test('admin.plans')
            ->call('openCreate')
            ->assertSet('isActive', true)
            ->set('businessGroup', 'education')
            ->assertSet('isActive', false)
            ->assertViewHas('formFeatures', BusinessGroup::Education->planFeatures())
            ->assertSee(FeatureKey::ResultAlerts->label())
            ->assertDontSee(FeatureKey::Couriers->label())
            ->set('name', 'Business')
            ->set('price', '3500')
            ->set('limits.products', '400')
            ->set('featureFlags.result_alerts', true)
            ->set('featureFlags.couriers', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Plan created, hidden for now. Activate it when the Schools & academies plans are ready.', type: 'success');

        $plan = Plan::sole();
        $this->assertSame(BusinessGroup::Education, $plan->business_group);
        $this->assertFalse($plan->is_active);
        $this->assertTrue($plan->feature_flags['result_alerts']);
        $this->assertArrayNotHasKey('couriers', $plan->feature_flags, 'A value forged for an outside feature is never stored.');
        $this->assertSame(400, $plan->limits['products']);
    }

    public function test_a_universal_plan_is_created_exactly_as_before(): void
    {
        Livewire::test('admin.plans')
            ->call('openCreate')
            ->set('businessGroup', 'food')
            ->set('businessGroup', '')
            ->assertSet('isActive', true)
            ->assertViewHas('formFeatures', FeatureKey::planCases())
            ->set('name', 'Starter')
            ->set('price', '4500')
            ->set('featureFlags.couriers', true)
            ->set('featureFlags.result_alerts', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'Plan created.', type: 'success');

        $plan = Plan::sole();
        $this->assertNull($plan->business_group);
        $this->assertTrue($plan->is_active);
        $this->assertEqualsCanonicalizing(array_column(FeatureKey::planCases(), 'value'), array_keys($plan->feature_flags));
        $this->assertEqualsCanonicalizing(array_column(LimitKey::cases(), 'value'), array_keys($plan->limits));
    }

    public function test_a_food_plan_has_no_sales_or_online_order_limit_fields(): void
    {
        Livewire::test('admin.plans')
            ->call('openCreate')
            ->set('businessGroup', 'food')
            ->assertViewHas('formCoreLimits', fn (array $limits) => ! in_array(LimitKey::SalesPerMonth, $limits, true) && in_array(LimitKey::Products, $limits, true))
            ->assertDontSee('id="limit-sales_per_month"', false)
            ->assertSee('id="limit-products"', false);
    }

    public function test_a_food_plans_online_store_row_offers_no_usage_limit_because_none_would_be_saved(): void
    {
        $toggle = 'wire:model.live="limited.online_orders_per_month"';

        $component = Livewire::test('admin.plans')
            ->call('openCreate')
            ->assertSee($toggle, false)
            ->set('businessGroup', 'food')
            ->assertSee(FeatureKey::OnlineStore->label())
            ->assertDontSee($toggle, false)
            // Food does count WhatsApp orders, so that row keeps its limit.
            ->assertSee('wire:model.live="limited.whatsapp_orders_per_month"', false);

        $component->set('businessGroup', 'online')->assertSee($toggle, false);
    }

    public function test_a_limit_switched_on_for_another_group_does_not_stop_a_plan_that_never_shows_it(): void
    {
        Livewire::test('admin.plans')
            ->call('openCreate')
            ->set('limited.online_orders_per_month', true)
            ->set('businessGroup', 'food')
            ->set('name', 'Kitchen')
            ->set('price', '3000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertArrayNotHasKey('online_orders_per_month', Plan::sole()->limits);

        // Where it is on the form, it still needs its number.
        Livewire::test('admin.plans')
            ->call('openCreate')
            ->set('limited.online_orders_per_month', true)
            ->set('businessGroup', 'online')
            ->set('name', 'Seller')
            ->set('price', '3000')
            ->call('save')
            ->assertHasErrors(['limits.online_orders_per_month' => 'required']);
    }

    /**
     * x-ui.select updates its label only when the user picks, so a dropdown we
     * set ourselves must be a new element (a new wire:key) or it keeps the old
     * label while the form holds another value. PHP can't see the label; this
     * pins what makes it right.
     */
    protected function assertDropdowns(Testable $form, string $group, string $interval, array &$seen): void
    {
        $form->assertSet('businessGroup', $group)->assertSet('billingInterval', $interval);

        foreach (['plan-group' => 'wire:model.live="businessGroup"', 'plan-interval' => 'wire:model="billingInterval"'] as $key => $model) {
            $this->assertSame(1, preg_match('/<div wire:key="('.$key.'-\d+)">\s*<div\s+x-data=(?:(?!wire:key=).)*?<select x-ref="native" '.preg_quote($model, '/').'/s', $form->html(), $match), $key.' wraps its dropdown.');
            $this->assertNotContains($match[1], $seen, 'The dropdown is rebuilt each time the form is filled.');
            $seen[] = $match[1];
        }
    }

    public function test_the_dropdowns_are_rebuilt_when_new_plan_is_opened_after_a_cancel_or_a_save(): void
    {
        $seen = [];
        $form = Livewire::test('admin.plans')->call('openCreate');
        $this->assertDropdowns($form, '', 'monthly', $seen);

        // Cancel only closes the dialog in the browser; the next New Plan resets the form.
        $form->set('businessGroup', 'education')->set('billingInterval', 'yearly')->call('openCreate');
        $this->assertDropdowns($form, '', 'monthly', $seen);
        $form->assertSet('isActive', true)->assertViewHas('formFeatures', FeatureKey::planCases());

        $form->set('businessGroup', 'education')->set('billingInterval', 'yearly')->set('name', 'School')->set('price', '3500')->call('save')->assertHasNoErrors()->call('openCreate');
        $this->assertDropdowns($form, '', 'monthly', $seen);
        $this->assertSame(BusinessGroup::Education, Plan::sole()->business_group);
    }

    public function test_the_dropdowns_are_rebuilt_when_editing_after_a_fresh_load_and_when_new_plan_follows_an_edit(): void
    {
        $school = $this->plan('School', BusinessGroup::Education, ['billing_interval' => 'yearly']);
        $seen = [];

        // The first thing done on a fresh page is an Edit: the page itself drew the dropdowns on Universal and Monthly.
        $form = Livewire::test('admin.plans');
        $this->assertDropdowns($form, '', 'monthly', $seen);
        $form->call('openEdit', $school->id);
        $this->assertDropdowns($form, 'education', 'yearly', $seen);
        $form->assertViewHas('formFeatures', BusinessGroup::Education->planFeatures());

        $form->call('openCreate');
        $this->assertDropdowns($form, '', 'monthly', $seen);
    }

    public function test_picking_a_group_does_not_rebuild_the_dropdown_under_the_user(): void
    {
        $form = Livewire::test('admin.plans')->call('openCreate');
        $version = $form->get('formVersion');

        $form->set('businessGroup', 'education')->assertSet('formVersion', $version);
    }

    public function test_after_editing_a_plan_with_a_fixed_group_new_plan_starts_on_universal(): void
    {
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, ['billing_interval' => 'yearly']);
        $this->shopOn($kitchen);
        $seen = [];

        $form = Livewire::test('admin.plans')
            ->call('openEdit', $kitchen->id)
            ->assertSeeInOrder(['data-group-locked', BusinessGroup::Food->label()], false)
            ->assertSet('billingInterval', 'yearly')
            ->call('openCreate');

        $this->assertDropdowns($form, '', 'monthly', $seen);
    }

    public function test_the_preview_compares_a_group_plan_only_with_its_own_groups_plans(): void
    {
        $this->plan('Universal Pro', null, ['feature_flags' => ['ads' => true]]);
        $this->plan('Kitchen Pro', BusinessGroup::Food, ['feature_flags' => ['couriers' => true]]);

        Livewire::test('admin.plans')
            ->call('openCreate')
            ->set('businessGroup', 'food')
            ->assertViewHas('preview', function (array $lines) {
                $labels = array_column($lines, 'label');

                // Couriers: offered by another Food plan, so listed as not included; Ads: only a universal plan has it.
                return in_array('Courier booking', $labels, true) && ! in_array(FeatureKey::Ads->label(), $labels, true);
            });
    }

    public function test_a_plans_group_can_change_while_no_shop_is_on_it(): void
    {
        $plan = $this->plan('Pro', BusinessGroup::Retail, ['feature_flags' => ['couriers' => true, 'services' => true]]);

        Livewire::test('admin.plans')
            ->call('openEdit', $plan->id)
            ->assertSet('groupLocked', false)
            ->set('businessGroup', 'online')
            ->call('save')
            ->assertHasNoErrors();

        $plan->refresh();
        $this->assertSame(BusinessGroup::Online, $plan->business_group);
        $this->assertTrue($plan->feature_flags['couriers']);
        $this->assertArrayNotHasKey('services', $plan->feature_flags);
    }

    public function test_a_plans_group_is_fixed_once_shops_are_on_it(): void
    {
        $universal = $this->plan('Starter');
        $food = $this->plan('Kitchen', BusinessGroup::Food);
        $this->shopOn($universal);
        $this->shopOn($food);

        foreach ([[$universal, '', 'food'], [$food, 'food', 'retail']] as [$plan, $group, $attempt]) {
            Livewire::test('admin.plans')
                ->call('openEdit', $plan->id)
                ->assertSet('groupLocked', true)
                ->assertSee('data-group-locked', false)
                ->set('businessGroup', $attempt)
                ->assertSet('businessGroup', $group)
                ->set('price', '7000')
                ->call('save')
                ->assertHasNoErrors();

            $plan->refresh();
            $this->assertSame($group === '' ? null : BusinessGroup::from($group), $plan->business_group);
            $this->assertSame('7000.00', $plan->price);
        }
    }

    public function test_the_list_is_split_by_group_and_says_who_sees_each(): void
    {
        $this->plan('Starter');
        $this->plan('Kitchen', BusinessGroup::Food);
        $this->plan('School draft', BusinessGroup::Education, ['is_active' => false]);

        Livewire::test('admin.plans')
            ->assertSeeInOrder(['Universal plans', 'Starter', BusinessGroup::Education->label(), 'School draft', BusinessGroup::Food->label(), 'Kitchen'])
            ->assertSee('all hidden, so '.BusinessGroup::Education->label().' still sees the universal plans')
            ->assertSee('shown to '.BusinessGroup::Food->label().' instead of the universal plans')
            ->assertDontSee('data-plan-section="retail"', false);
    }

    public function test_plans_move_only_within_their_own_group(): void
    {
        $a = $this->plan('A');
        $b = $this->plan('B');
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food);
        $bakery = $this->plan('Bakery', BusinessGroup::Food);

        Livewire::test('admin.plans')->call('move', $kitchen->id, 'up')->call('move', $b->id, 'up');

        $this->assertSame(['B', 'A'], Plan::forGroup(null)->ordered()->pluck('name')->all());
        $this->assertSame(['Kitchen', 'Bakery'], Plan::forGroup(BusinessGroup::Food)->ordered()->pluck('name')->all(), 'Kitchen was already first in its group.');

        Livewire::test('admin.plans')->call('move', $bakery->id, 'up');
        $this->assertSame(['Bakery', 'Kitchen'], Plan::forGroup(BusinessGroup::Food)->ordered()->pluck('name')->all());
        $this->assertSame(['B', 'A'], Plan::forGroup(null)->ordered()->pluck('name')->all());
    }

    public function test_activating_a_groups_first_plan_asks_first_and_says_it_replaces_the_universal_plans(): void
    {
        $this->plan('Starter');
        $first = $this->plan('Basic', BusinessGroup::Education, ['is_active' => false]);
        $second = $this->plan('Pro', BusinessGroup::Education, ['is_active' => false]);

        Livewire::test('admin.plans')
            ->assertSee('plan to go live. From now on', false)
            ->call('toggleActive', $first->id)
            ->assertDispatched('toast', message: 'Plan is now shown. '.BusinessGroup::Education->label().' businesses now see their own plans instead of the universal ones.', type: 'success')
            ->call('toggleActive', $second->id)
            ->assertDispatched('toast', message: 'Plan is now shown on the pricing page.', type: 'success');

        $this->assertSame([$first->id, $second->id], Plan::availableTo(BusinessGroup::Education)->modelKeys());

        Livewire::test('admin.plans')
            ->call('toggleActive', $first->id)
            ->call('toggleActive', $second->id)
            ->assertDispatched('toast', message: 'Plan hidden. '.BusinessGroup::Education->label().' has no active plans left, so it sees the universal plans again. Shops already on it are not affected.', type: 'success');

        $this->assertSame(['Starter'], Plan::availableTo(BusinessGroup::Education)->pluck('name')->all());
    }

    public function test_editing_a_group_plan_updates_its_own_shops_and_no_others(): void
    {
        $food = $this->plan('Kitchen', BusinessGroup::Food, ['feature_flags' => ['couriers' => false]]);
        $universal = $this->plan('Starter', null, ['feature_flags' => ['couriers' => false]]);
        $kitchen = $this->shopOn($food);
        $other = $this->shopOn($universal, 'kiryana');

        Livewire::test('admin.plans')
            ->call('openEdit', $food->id)
            ->set('featureFlags.couriers', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue((bool) $kitchen->fresh()->couriers_enabled);
        $this->assertFalse((bool) $other->fresh()->couriers_enabled);
    }
}
