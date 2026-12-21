<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PlanChangeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Plans sold to one business group (plans.business_group, pricing redesign
 * S1, 2026-12-02). Since 2026-12-18 every plan belongs to one group: the
 * universal plans (null) were deleted, and null is left only on the fixture
 * plans tests restore (TestCase::restoreLegacyPlans), which get everything.
 * Shops on those, and shops with no plan, must come out exactly as they were
 * however many group plans are added or edited.
 */
class PlanBusinessGroupTest extends TestCase
{
    use RefreshDatabase;

    protected function plan(string $name, ?BusinessGroup $group = null, array $flags = [], array $limits = [], float $price = 5000, bool $active = true): Plan
    {
        return Plan::create([
            'business_group' => $group,
            'name' => $name,
            'price' => $price,
            'billing_interval' => 'monthly',
            'features' => [],
            'limits' => $limits,
            'feature_flags' => $flags,
            'trial_days' => 15,
            'is_active' => $active,
        ]);
    }

    /** Every plan feature ticked and every limit set, before any group trims them. */
    protected function everything(): array
    {
        return [
            collect(FeatureKey::planCases())->mapWithKeys(fn (FeatureKey $f) => [$f->value => true])->all(),
            collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $k) => [$k->value => 50])->all(),
        ];
    }

    protected function shopOn(?Plan $plan, string $category = 'mobile_electronics', array $attributes = []): Shop
    {
        $shop = Shop::create($attributes + [
            'name' => 'Shop '.uniqid(),
            'business_category' => $category,
            'plan_id' => $plan?->id,
            'plan_type' => 'monthly',
            'subscription_status' => 'active',
            'subscription_start_date' => now()->toDateString(),
        ]);
        User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        app(Entitlements::class)->syncFeatureFlags($shop);

        return $shop->fresh();
    }

    /** What a shop gets from billing: every feature switch, every limit, the price it pays. */
    protected function entitlementState(Shop $shop): array
    {
        $shop = $shop->fresh();
        $entitlements = app(Entitlements::class);

        return [
            'plan_id' => $shop->plan_id,
            'price' => $shop->planPrice(),
            'features' => collect(FeatureKey::cases())->mapWithKeys(fn (FeatureKey $f) => [$f->value => (bool) $shop->{$f->column()}])->all(),
            'limits' => collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $k) => [$k->value => $entitlements->limit($shop, $k)])->all(),
        ];
    }

    public function test_the_migration_deletes_universal_and_old_services_plans_and_leaves_their_shops_without_one(): void
    {
        $universal = $this->plan('Business');
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food);
        $onUniversal = $this->shopOn($universal, 'restaurant', ['custom_plan_price' => 3100]);
        $onKitchen = $this->shopOn($kitchen, 'restaurant', ['custom_plan_price' => 2900]);
        $services = DB::table('plans')->insertGetId(['business_group' => 'service_trades', 'name' => 'Old services', 'price' => 1000, 'billing_interval' => 'monthly', 'features' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        (require database_path('migrations/2027_01_01_090000_remove_universal_plans.php'))->up();

        $this->assertSame(0, Plan::whereNull('business_group')->count());
        $this->assertNull(Plan::find($services));
        $this->assertSame([$kitchen->id], Plan::pluck('id')->all());
        $this->assertSame([null, null], [$onUniversal->fresh()->plan_id, $onUniversal->fresh()->custom_plan_price]);
        $this->assertSame([$kitchen->id, '2900.00'], [$onKitchen->fresh()->plan_id, $onKitchen->fresh()->custom_plan_price]);
    }

    public function test_existing_shops_on_universal_plans_or_no_plan_are_untouched_by_group_plans_being_added_and_edited(): void
    {
        [$flags, $limits] = $this->everything();
        $universal = $this->plan('Business', null, ['couriers' => true, 'result_alerts' => true, 'payroll' => false], ['products' => 300, 'sales_per_month' => 900]);
        $shops = [
            $this->shopOn($universal),
            $this->shopOn($universal, 'school', ['custom_plan_price' => 3100]),
            $this->shopOn($universal, 'restaurant', ['feature_overrides' => ['payroll' => true]]),
            $this->shopOn(null, 'salon'),
        ];
        $before = array_map(fn (Shop $shop) => $this->entitlementState($shop), $shops);

        foreach (BusinessGroup::cases() as $group) {
            $groupPlan = $this->plan('Business', $group, $flags, $limits, 1);
            $groupPlan->update(['price' => 2, 'feature_flags' => []]);
            app(Entitlements::class)->syncPlan($groupPlan);
        }

        $this->assertSame($before, array_map(fn (Shop $shop) => $this->entitlementState($shop), $shops));
        $this->assertFalse(app(Entitlements::class)->governed($shops[3]->fresh()));
    }

    /** @return array<string, array{BusinessGroup, list<string>}> owner's map, 2026-12-02; stock features only where something keeps stock (2026-12-18) */
    public static function featureMap(): array
    {
        $everyGroup = ['whatsapp_messaging', 'social', 'ads', 'branding', 'payroll'];
        $stock = ['barcode', 'import', 'purchase_orders'];

        return [
            'retail' => [BusinessGroup::Retail, [...$everyGroup, ...$stock, 'whatsapp_ordering', 'online_store', 'couriers', 'services']],
            'wholesale' => [BusinessGroup::Wholesale, [...$everyGroup, ...$stock, 'whatsapp_ordering']],
            'online' => [BusinessGroup::Online, [...$everyGroup, ...$stock, 'whatsapp_ordering', 'online_store', 'couriers']],
            // Services split in two on 2026-12-18; salons, spas, gyms and trainers keep no stock (BusinessCategory::keepsStock).
            'salon-gym' => [BusinessGroup::SalonFitness, $everyGroup],
            'repair' => [BusinessGroup::RepairCentres, [...$everyGroup, ...$stock]],
            'education' => [BusinessGroup::Education, [...$everyGroup, 'result_alerts']],
            'food' => [BusinessGroup::Food, [...$everyGroup, ...$stock, 'whatsapp_ordering', 'online_store', 'couriers']],
            'company' => [BusinessGroup::Company, [...$everyGroup, ...$stock, 'whatsapp_ordering']],
            // A courier's own tools (parcels, riders, COD) are its rows; it sells nothing from stock.
            'courier' => [BusinessGroup::Courier, $everyGroup],
        ];
    }

    #[DataProvider('featureMap')]
    public function test_each_group_offers_exactly_its_agreed_plan_features(BusinessGroup $group, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, array_column($group->planFeatures(), 'value'));
    }

    #[DataProvider('featureMap')]
    public function test_a_group_plan_stores_only_its_groups_features_and_limits(BusinessGroup $group, array $expected): void
    {
        [$flags, $limits] = $this->everything();
        $plan = $this->plan('Pro', $group, $flags, $limits)->fresh();

        $this->assertEqualsCanonicalizing($expected, array_keys($plan->feature_flags));
        $this->assertEqualsCanonicalizing(array_column($group->planLimits(), 'value'), array_keys($plan->limits));

        // Saving again (the editor does) can't bring an outside feature back.
        $plan->update(['feature_flags' => $flags]);
        $this->assertEqualsCanonicalizing($expected, array_keys($plan->fresh()->feature_flags));
    }

    public function test_a_universal_plan_is_stored_exactly_as_given(): void
    {
        [$flags, $limits] = $this->everything();
        $plan = $this->plan('Everything', null, $flags, $limits)->fresh();

        $this->assertEqualsCanonicalizing($flags, $plan->feature_flags);
        $this->assertEqualsCanonicalizing($limits, $plan->limits);
        $this->assertSame(FeatureKey::planCases(), $plan->featureCases());
        $this->assertSame(LimitKey::cases(), $plan->limitCases());
    }

    public function test_group_limits_leave_out_what_the_group_never_counts_or_cannot_use(): void
    {
        $food = BusinessGroup::Food->planLimits();
        $this->assertNotContains(LimitKey::SalesPerMonth, $food);
        $this->assertNotContains(LimitKey::OnlineOrdersPerMonth, $food);
        $this->assertContains(LimitKey::Products, $food);
        $this->assertContains(LimitKey::WhatsAppOrdersPerMonth, $food);

        // A school's fee vouchers aren't counted as sales, and it keeps no products: neither limit has a role there.
        $education = BusinessGroup::Education->planLimits();
        $this->assertNotContains(LimitKey::SalesPerMonth, $education);
        $this->assertNotContains(LimitKey::Products, $education);
        $this->assertContains(LimitKey::StaffUsers, $education);
        $this->assertContains(LimitKey::Branches, $education);
        $this->assertContains(LimitKey::WhatsAppMessagesPerMonth, $education);
        $this->assertContains(LimitKey::MarketingPostsPerMonth, $education);
        $this->assertNotContains(LimitKey::WhatsAppOrdersPerMonth, $education);
        $this->assertNotContains(LimitKey::OnlineOrdersPerMonth, $education);

        // A salon or gym sells from its service menu, not products; a company has products for its manufacturers and importers.
        $this->assertNotContains(LimitKey::Products, BusinessGroup::SalonFitness->planLimits());
        $this->assertContains(LimitKey::SalesPerMonth, BusinessGroup::SalonFitness->planLimits());
        $this->assertContains(LimitKey::Products, BusinessGroup::Company->planLimits());

        $this->assertSame(LimitKey::cases(), BusinessGroup::Retail->planLimits());
    }

    public function test_a_shop_moved_onto_a_group_plan_keeps_its_own_switch_for_features_outside_the_group(): void
    {
        $universal = $this->plan('Old', null, ['couriers' => true, 'online_store' => true]);
        $school = $this->shopOn($universal, 'school');
        $this->assertTrue((bool) $school->couriers_enabled);

        $education = $this->plan('Business', BusinessGroup::Education, ['couriers' => false, 'online_store' => false, 'result_alerts' => true, 'payroll' => true]);
        $school->update(['plan_id' => $education->id]);
        app(Entitlements::class)->syncFeatureFlags($school->fresh());
        $school = $school->fresh();

        $this->assertTrue((bool) $school->couriers_enabled, 'Couriers are outside Education: the plan does not mention them.');
        $this->assertTrue((bool) $school->online_store_enabled);
        $this->assertTrue((bool) $school->result_alerts_enabled);
        $this->assertTrue((bool) $school->payroll_enabled);
    }

    public function test_available_plans_are_only_the_groups_own_active_ones(): void
    {
        Plan::query()->delete();
        $this->plan('Starter');
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food);
        $this->plan('Old kitchen', BusinessGroup::Food, active: false);
        $this->plan('Draft school', BusinessGroup::Education, active: false);

        $this->assertSame([$kitchen->id], Plan::availableTo(BusinessGroup::Food)->modelKeys());
        $this->assertSame([], Plan::availableTo(BusinessGroup::Education)->modelKeys(), 'Only inactive school plans: nothing on offer.');
        $this->assertSame([], Plan::availableTo(BusinessGroup::Retail)->modelKeys(), 'A plan with no group is never offered.');
        $this->assertSame([], Plan::availableTo(null)->modelKeys());
    }

    public function test_a_group_plans_pricing_lines_list_only_its_own_limits_and_features(): void
    {
        $plan = $this->plan('Business', BusinessGroup::Food, ['couriers' => true, 'result_alerts' => true, 'services' => true], ['sales_per_month' => 100, 'products' => 200]);
        $labels = array_column($plan->fresh()->pricingLines(), 'label');

        $this->assertContains('Courier booking', $labels);
        $this->assertContains('200 products', $labels);
        $this->assertNotContains(FeatureKey::ResultAlerts->label(), $labels);
        $this->assertNotContains(FeatureKey::Services->label(), $labels);
        $this->assertEmpty(array_filter($labels, fn (string $label) => str_contains($label, 'sale')));

        $school = $this->plan('Business', BusinessGroup::Education, ['result_alerts' => true]);
        $schoolLabels = array_column($school->fresh()->pricingLines(), 'label');
        $this->assertContains(FeatureKey::ResultAlerts->label(), $schoolLabels);
        $this->assertNotContains('Courier booking', $schoolLabels, 'Not even as "not included".');
    }

    public function test_a_universal_plans_pricing_lines_still_list_every_plan_feature(): void
    {
        $plan = $this->plan('Basic', null, ['barcode' => true]);
        $lines = collect($plan->fresh()->pricingLines());

        $this->assertCount(count(LimitKey::core()) + count(FeatureKey::planCases()), $lines);
        $this->assertTrue($lines->firstWhere('label', FeatureKey::ResultAlerts->label())['included'] === false);
    }

    public function test_admin_names_say_the_group_because_plan_names_repeat_across_groups(): void
    {
        $this->assertSame('Business · Schools & academies', $this->plan('Business', BusinessGroup::Education)->adminName());
        $this->assertSame('Business · No business type', $this->plan('Business')->adminName());
    }

    public function test_an_owner_on_a_universal_plan_can_switch_only_to_another_universal_plan(): void
    {
        $from = $this->plan('Starter', null, price: 4000);
        $to = $this->plan('Bigger', null, price: 6000);
        $school = $this->plan('Business', BusinessGroup::Education);
        $shop = $this->shopOn($from, 'school');
        $changes = app(PlanChangeService::class);

        $this->assertFalse($changes->offers($shop, $school));
        $this->assertTrue($changes->offers($shop, $to));

        try {
            $changes->request($shop, $school, null);
            $this->fail('A universal shop moved itself onto a group plan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('isn’t available for your shop', $e->getMessage());
        }

        $this->assertSame($from->id, $shop->fresh()->plan_id);
        $this->assertNotNull($changes->request($shop, $to, null));
    }

    public function test_an_owner_on_a_group_plan_can_switch_only_within_that_group(): void
    {
        $basic = $this->plan('Basic', BusinessGroup::Food);
        $pro = $this->plan('Pro', BusinessGroup::Food);
        $shop = $this->shopOn($basic, 'restaurant');
        $changes = app(PlanChangeService::class);

        $this->assertTrue($changes->offers($shop, $pro));
        $this->assertFalse($changes->offers($shop, $this->plan('Starter')));
        $this->assertFalse($changes->offers($shop, $this->plan('Pro', BusinessGroup::Retail)));
    }

    public function test_the_billing_screen_lists_only_plans_the_owner_can_switch_to(): void
    {
        $from = $this->plan('Starter Universal', null, price: 4000);
        $this->plan('Bigger Universal', null, price: 6000);
        $this->plan('School Special', BusinessGroup::Education, price: 2000);
        $shop = $this->shopOn($from, 'school');
        $owner = User::where('shop_id', $shop->id)->firstOrFail();

        $this->actingAs($owner);
        Livewire::test('billing.index')
            ->assertSee('Bigger Universal')
            ->assertDontSee('School Special');
    }
}
