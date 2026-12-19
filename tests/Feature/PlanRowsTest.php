<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FoodTool;
use App\Enums\OnlineTool;
use App\Enums\ShopModule;
use App\Exceptions\UsageLimitReached;
use App\Models\DiningTable;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Support\PlanCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Plan rows (B0, owner 2026-12-18): every group tool, Retail counter module
 * and plan feature is a row its group's plans tick, with an optional limit.
 * A tool is usable only when the trade has it AND the plan includes it;
 * a plan that doesn't mention a row leaves it on; a row's limit is enforced
 * where its record is made.
 */
class PlanRowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Plan::query()->delete();
    }

    protected function plan(BusinessGroup $group, array $flags = [], array $limits = []): Plan
    {
        return Plan::create([
            'business_group' => $group, 'name' => 'Plan '.uniqid(), 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => $limits, 'feature_flags' => $flags, 'trial_days' => 0, 'is_active' => true,
        ]);
    }

    protected function shopOn(?Plan $plan, string $category, array $attributes = []): Shop
    {
        $shop = Shop::create($attributes + [
            'name' => 'Shop '.uniqid(), 'business_category' => $category, 'plan_id' => $plan?->id, 'plan_type' => 'monthly',
            'subscription_status' => 'active', 'subscription_start_date' => now()->subDays(5)->toDateString(),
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

    public function test_every_group_has_rows_and_the_free_ones_are_left_out(): void
    {
        foreach (BusinessGroup::cases() as $group) {
            $keys = PlanCatalogue::keysFor($group);

            $this->assertNotEmpty(array_filter($keys, fn (string $key) => str_starts_with($key, 'tool:')), $group->label().' has no tool rows');
            $this->assertNotContains('tool:website', $keys, 'Get a website stays free');
            $this->assertSame(count($keys), count(array_unique($keys)));
        }

        $this->assertContains('module:repairs', PlanCatalogue::keysFor(BusinessGroup::Retail));
        $this->assertContains('module:nadra-verifications', PlanCatalogue::keysFor(BusinessGroup::Retail));
        $this->assertNotContains('module:repairs', PlanCatalogue::keysFor(BusinessGroup::RepairCentres));
        // Variants, weighed items, expiry and the ledger aren't plan rows.
        $this->assertEmpty(array_intersect(['variants', 'measured_units', 'expiry_tracking', 'ledger'], PlanCatalogue::keysFor(BusinessGroup::Retail)));
    }

    public function test_a_row_only_some_sub_types_have_says_who(): void
    {
        $this->assertSame('Tables & dine-in (for restaurants)', PlanCatalogue::row(BusinessGroup::Food, 'tool:tables')->displayLabel());
        $this->assertSame('Menu & recipes', PlanCatalogue::row(BusinessGroup::Food, 'tool:menu')->displayLabel());
        $this->assertSame('Member check-ins (for gyms and personal trainers)', PlanCatalogue::row(BusinessGroup::SalonFitness, 'tool:check_ins')->displayLabel());
        $this->assertSame('Used phone buyback & trade-in (for mobile shops)', PlanCatalogue::row(BusinessGroup::Retail, 'module:buybacks')->displayLabel());
    }

    public function test_a_tool_needs_the_trade_and_the_plan(): void
    {
        $with = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => true]), 'restaurant');
        $without = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => false]), 'restaurant');
        $bakery = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => true]), 'bakery');

        $this->assertTrue($with->usesTool(FoodTool::Tables));
        $this->assertFalse($without->usesTool(FoodTool::Tables));
        $this->assertTrue($without->tradeUsesTool(FoodTool::Tables));
        $this->assertFalse($bakery->usesTool(FoodTool::Tables), 'a bakery has no tables whatever its plan says');
        $this->assertTrue($without->usesTool(FoodTool::Kitchen), 'a row the plan doesn’t mention stays on');
    }

    public function test_an_unticked_tool_screen_is_not_found(): void
    {
        $school = $this->shopOn($this->plan(BusinessGroup::Education, ['tool:students' => false]), 'school');
        $this->actingAs($this->owner($school))->get(route('students.index'))->assertNotFound();

        $open = $this->shopOn($this->plan(BusinessGroup::Education, ['tool:students' => true]), 'school');
        $this->actingAs($this->owner($open))->get(route('students.index'))->assertOk();
    }

    public function test_a_shop_with_no_plan_or_a_plan_saved_before_rows_keeps_every_tool(): void
    {
        $this->assertTrue($this->shopOn(null, 'restaurant')->usesTool(FoodTool::Tables));
        $this->assertTrue($this->shopOn($this->plan(BusinessGroup::Food), 'restaurant')->usesTool(FoodTool::Tables));
    }

    public function test_an_admin_override_beats_the_plan_for_one_shop(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => false]), 'restaurant');

        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])
            ->call('setRowOverride', 'tool:tables', 'on')->assertHasNoErrors();
        $this->assertTrue($shop->fresh()->usesTool(FoodTool::Tables));

        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop->fresh()])
            ->call('setRowOverride', 'tool:tables', 'plan');
        $this->assertFalse($shop->fresh()->usesTool(FoodTool::Tables));
    }

    public function test_a_retail_counter_module_follows_its_row(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Retail, ['module:repairs' => false]), 'mobile_electronics');

        $this->assertTrue($shop->isScreenDisabled(ShopModule::Repairs->mainScreen()));
        $this->actingAs($this->owner($shop))->get(route('repairs.index'))->assertForbidden();

        $other = $this->shopOn($this->plan(BusinessGroup::Retail, ['module:repairs' => true]), 'mobile_electronics');
        $this->assertFalse($other->isScreenDisabled(ShopModule::Repairs->mainScreen()));
    }

    public function test_a_row_limit_stops_the_next_record_wherever_it_is_made(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => true], ['tool:tables' => 1]), 'restaurant');

        DiningTable::create(['shop_id' => $shop->id, 'name' => 'T1']);

        try {
            DiningTable::create(['shop_id' => $shop->id, 'name' => 'T2']);
            $this->fail('The second table should be refused.');
        } catch (UsageLimitReached $e) {
            $this->assertStringContainsString('1 table', $e->getMessage());
        }

        $this->assertSame(1, DiningTable::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_a_limit_reached_in_a_screen_is_a_message(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => true], ['tool:tables' => 1]), 'restaurant');
        DiningTable::create(['shop_id' => $shop->id, 'name' => 'T1']);

        Livewire::actingAs($this->owner($shop))->test('food-setup.index')
            ->set('tableName', 'T2')
            ->call('saveTable')
            ->assertDispatched('toast', type: 'error');

        $this->assertSame(1, DiningTable::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_a_shop_limit_override_replaces_the_plans(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Food, ['tool:tables' => true], ['tool:tables' => 1]), 'restaurant');
        DiningTable::create(['shop_id' => $shop->id, 'name' => 'T1']);

        Livewire::actingAs($this->admin())->test('admin.shops.show', ['shop' => $shop])->call('setRowLimit', 'tool:tables', '3');
        DiningTable::create(['shop_id' => $shop->id, 'name' => 'T2']);

        $this->assertSame(3, app(Entitlements::class)->rowLimit($shop->fresh(), PlanCatalogue::row(BusinessGroup::Food, 'tool:tables')));
        $this->assertSame(2, DiningTable::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
    }

    public function test_a_plan_keeps_only_its_own_groups_rows(): void
    {
        $plan = $this->plan(BusinessGroup::Food, ['tool:tables' => true, 'tool:students' => true, 'module:repairs' => false], ['tool:tables' => 4, 'tool:students' => 9]);

        $this->assertSame(['tool:tables' => true], $plan->fresh()->feature_flags);
        $this->assertSame(['tool:tables' => 4], $plan->fresh()->limits);
    }

    public function test_pricing_lines_show_every_row_with_the_unticked_struck_through(): void
    {
        $flags = array_fill_keys(PlanCatalogue::keysFor(BusinessGroup::Food), true);
        $flags['tool:tables'] = false;
        $plan = $this->plan(BusinessGroup::Food, $flags, ['tool:food_orders' => 300]);

        $lines = collect($plan->fresh()->pricingLines())->whereNotNull('key')->keyBy('key');

        // Core limits are rows too (2026-12-18): a food plan lists products, staff and branches, never sales.
        $this->assertCount(count(PlanCatalogue::listFor(BusinessGroup::Food)), $lines);
        $this->assertSame(['products', 'staff_users', 'branches'], $lines->keys()->take(3)->all());
        $this->assertSame('Unlimited products', $lines['products']['label']);
        $this->assertArrayNotHasKey('sales_per_month', $lines->all());
        $this->assertFalse($lines['tool:tables']['included']);
        $this->assertSame('Tables & dine-in (for restaurants)', $lines['tool:tables']['label']);
        $this->assertSame('300 food orders a month', $lines['tool:food_orders']['detail']);
        $this->assertSame('Unlimited menu items', $lines['tool:menu']['detail']);
        // Unticked rows come last.
        $this->assertSame('tool:tables', $lines->keys()->last());
    }

    public function test_the_editor_builds_its_rows_from_the_group_and_saves_ticks_and_limits(): void
    {
        $component = Livewire::actingAs($this->admin())->test('admin.plans')
            ->call('openCreate')
            ->set('businessGroup', BusinessGroup::Food->value)
            ->assertSeeHtml('data-plan-row="tool:tables"')
            ->assertDontSeeHtml('data-plan-row="tool:students"')
            // New plans start with tools on and features off.
            ->assertSet('featureFlags.tool:tables', true)
            ->assertSet('featureFlags.whatsapp_ordering', false)
            ->set('name', 'Kitchen')
            ->set('price', '4000')
            ->set('featureFlags.tool:tables', false)
            ->set('limited.tool:food_orders', true)
            ->call('save')
            ->assertHasErrors('limits.tool:food_orders');

        $component->set('limits.tool:food_orders', '500')->call('save')->assertHasNoErrors();

        $plan = Plan::where('name', 'Kitchen')->sole();
        $this->assertFalse($plan->feature_flags['tool:tables']);
        $this->assertTrue($plan->feature_flags['tool:menu']);
        $this->assertSame(500, $plan->limits['tool:food_orders']);
        $this->assertNull($plan->limits['tool:menu']);
        $this->assertSame(BusinessGroup::Food, $plan->business_group);
    }

    public function test_the_editor_needs_a_business_type(): void
    {
        Livewire::actingAs($this->admin())->test('admin.plans')
            ->call('openCreate')
            ->set('name', 'Nobody’s')
            ->set('price', '1000')
            ->call('save')
            ->assertHasErrors('businessGroup');
    }

    public function test_the_plan_list_strikes_through_unticked_rows(): void
    {
        $this->plan(BusinessGroup::Online, ['tool:paylinks' => false]);

        $html = Livewire::actingAs($this->admin())->test('admin.plans')->html();
        // Livewire marks the @unless block with comments around the hidden prefix.
        $this->assertMatchesRegularExpression('#<span class="sr-only">Not included: </span>(<!--\[if ENDBLOCK\]><!\[endif\]-->)?JazzCash payment links#', $html);
    }

    public function test_one_pricing_page_opens_on_the_chosen_group_and_strikes_through_its_unticked_rows(): void
    {
        $food = $this->plan(BusinessGroup::Food, ['tool:qr_ordering' => false]);
        $this->plan(BusinessGroup::Retail);

        $page = $this->get('/pricing/food')->assertOk()
            ->assertSee('data-pricing-picker', false)
            ->assertSee('data-pricing-panel="food"', false)
            ->assertSee('data-plan-card="'.$food->id.'"', false);
        $html = $page->getContent();

        $this->assertSame(count(BusinessGroup::cases()), substr_count($html, 'data-pricing-panel="'));
        $this->assertMatchesRegularExpression('#data-pricing-panel="food"\s*>#', $html, 'The chosen group is shown');
        $this->assertMatchesRegularExpression('#data-pricing-panel="retail"\s+hidden#', $html, 'Other groups wait hidden');
        $this->assertMatchesRegularExpression('#<option value="food"[^>]*selected#', $html);
        $this->assertMatchesRegularExpression('#data-plan-card="'.$food->id.'".*?Not included: </span>Table QR ordering#s', $html, 'An unticked row is struck through');

        $this->assertMatchesRegularExpression('#<option value="retail"[^>]*selected#', $this->get('/pricing')->assertOk()->getContent());
        $this->get('/pricing/services')->assertRedirect('/pricing/salon-gym');
        $this->get('/pricing/universal')->assertNotFound();
    }

    public function test_the_owner_sees_the_plans_tools_on_plan_and_usage(): void
    {
        $shop = $this->shopOn($this->plan(BusinessGroup::Online, ['tool:paylinks' => false]), 'daraz_seller');

        $this->assertFalse($shop->usesTool(OnlineTool::PaymentLinks));
        $this->actingAs($this->owner($shop))->get(route('billing.index'))
            ->assertOk()
            ->assertSee('JazzCash payment links')
            ->assertSee('Not in your plan');
    }
}
