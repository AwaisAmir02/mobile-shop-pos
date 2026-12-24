<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\CourierKey;
use App\Enums\FoodTool;
use App\Enums\ShopModule;
use App\Enums\ShopScreen;
use App\Enums\WriteOffReason;
use App\Models\KitchenStation;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Food group's sub-types, tools, combinations, defaults and screen gating, and that nothing leaks to other shops. */
class FoodGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_group_offers_restaurant_home_kitchen_bakery_and_catering(): void
    {
        // Catering joined with P2 (2026-11-28).
        $this->assertSame([BusinessCategory::Restaurant, BusinessCategory::HomeKitchen, BusinessCategory::Bakery, BusinessCategory::Catering], BusinessGroup::Food->signupCases());

        foreach (BusinessGroup::Food->signupCases() as $category) {
            $this->assertSame(BusinessGroup::Food, $category->group());
        }
    }

    public function test_each_sub_type_gets_its_own_tools(): void
    {
        $this->assertSame([FoodTool::Orders, FoodTool::Menu, FoodTool::Kitchen, FoodTool::Riders, FoodTool::Tables, FoodTool::Reservations, FoodTool::QrOrdering, FoodTool::Platforms], BusinessCategory::Restaurant->foodTools());
        $this->assertSame([FoodTool::Orders, FoodTool::Menu, FoodTool::Kitchen, FoodTool::Riders, FoodTool::Platforms, FoodTool::MealPlans], BusinessCategory::HomeKitchen->foodTools());
        $this->assertSame(
            [FoodTool::Orders, FoodTool::Menu, FoodTool::Riders, FoodTool::Production, FoodTool::CakeOrders, FoodTool::Platforms, FoodTool::MealPlans],
            BusinessCategory::Bakery->foodTools(),
        );
        $this->assertSame([FoodTool::Orders, FoodTool::Menu, FoodTool::Catering], BusinessCategory::Catering->foodTools());

        foreach (BusinessCategory::cases() as $category) {
            if ($category->group() !== BusinessGroup::Food) {
                $this->assertSame([], $category->foodTools(), $category->value);
            }
        }
    }

    public function test_a_restaurant_with_a_bakery_counter_gets_both_and_nothing_else_combines(): void
    {
        $this->assertSame([BusinessCategory::Bakery, BusinessCategory::Catering], BusinessCategory::Restaurant->combinesWith());
        $this->assertSame([BusinessCategory::Restaurant], BusinessCategory::Bakery->combinesWith());
        $this->assertSame([BusinessCategory::Restaurant], BusinessCategory::Catering->combinesWith());
        $this->assertSame([], BusinessCategory::HomeKitchen->combinesWith());

        $shop = Shop::create(['name' => 'Grill & Bake', 'business_category' => 'restaurant', 'business_addons' => ['bakery', 'salon']]);

        $this->assertTrue($shop->usesTool(FoodTool::Production));
        $this->assertTrue($shop->usesTool(FoodTool::Tables));
        $this->assertSame([BusinessCategory::Bakery], $shop->businessAddons());
    }

    public function test_dine_in_is_a_restaurant_switch_and_a_home_kitchen_has_no_floor(): void
    {
        $restaurant = Shop::create(['name' => 'Burger Corner', 'business_category' => 'restaurant']);
        $this->assertTrue($restaurant->servesDineIn());

        $restaurant->update(['food_dine_in' => false]);
        $this->assertFalse($restaurant->fresh()->servesDineIn(), 'A counter-only restaurant (fast food, juice corner, stall).');

        $this->assertFalse(Shop::create(['name' => 'Ammi ka Khana', 'business_category' => 'home_kitchen'])->servesDineIn());
    }

    #[DataProvider('foodCategories')]
    public function test_a_new_food_shop_starts_with_a_station_expiry_tracking_and_weighed_quantities(string $category): void
    {
        $shop = Shop::create(['name' => 'New '.$category, 'business_category' => $category]);
        app(BusinessCategories::class)->applyDefaults($shop);
        $shop->refresh();

        $this->assertSame(['Kitchen'], KitchenStation::withoutGlobalScopes()->where('shop_id', $shop->id)->pluck('name')->all());
        $this->assertTrue($shop->expiry_tracking_enabled);
        $this->assertTrue($shop->measured_units_enabled);
    }

    public static function foodCategories(): array
    {
        return ['restaurant' => ['restaurant'], 'home kitchen' => ['home_kitchen'], 'bakery' => ['bakery'], 'catering' => ['catering']];
    }

    public function test_food_screens_are_listed_only_for_food_shops(): void
    {
        $food = Shop::create(['name' => 'Grill', 'business_category' => 'restaurant']);
        $kiryana = Shop::create(['name' => 'Store', 'business_category' => 'kiryana']);

        $this->assertArrayHasKey('Food', ShopScreen::grouped($food));
        $this->assertArrayNotHasKey('Food', ShopScreen::grouped($kiryana));
        $this->assertArrayNotHasKey('Food', ShopModule::grouped($kiryana));
        $this->assertSame([ShopScreen::FoodOrders, ShopScreen::Kitchen], ShopModule::FoodOrders->screens());
    }

    public function test_every_food_screen_is_not_found_for_another_shop(): void
    {
        $shop = Shop::create(['name' => 'Store', 'business_category' => 'kiryana']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));

        foreach (['/food-orders', '/kitchen', '/menu', '/food-setup', '/riders', '/production', '/cake-orders', '/food-reports'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_a_home_kitchen_has_no_bakery_screens_and_a_bakery_no_kitchen_display(): void
    {
        $home = Shop::create(['name' => 'Ammi ka Khana', 'business_category' => 'home_kitchen']);
        $this->actingAs(User::factory()->create(['shop_id' => $home->id, 'is_owner' => true]));
        $this->get('/production')->assertNotFound();
        $this->get('/kitchen')->assertOk();

        $bakery = Shop::create(['name' => 'Sweet Bites', 'business_category' => 'bakery']);
        $this->actingAs(User::factory()->create(['shop_id' => $bakery->id, 'is_owner' => true]));
        $this->get('/kitchen')->assertNotFound();
        $this->get('/production')->assertOk();
        $this->get('/cake-orders')->assertOk();
    }

    public function test_food_write_off_reasons_and_the_own_rider_courier_stay_out_of_other_shops_lists(): void
    {
        $food = Shop::create(['name' => 'Grill', 'business_category' => 'restaurant']);
        $kiryana = Shop::create(['name' => 'Store', 'business_category' => 'kiryana']);

        $this->assertContains(WriteOffReason::Wastage, WriteOffReason::offeredTo($food));
        $this->assertSame([WriteOffReason::Expired, WriteOffReason::Damaged, WriteOffReason::Lost, WriteOffReason::CountCorrection, WriteOffReason::Other], WriteOffReason::offeredTo($kiryana));
        $this->assertNotContains(CourierKey::OwnRider, CourierKey::typedIn());
        $this->assertNotContains(CourierKey::OwnRider, CourierKey::connectable());
    }

    public function test_tool_values_are_unique_across_every_tool_enum(): void
    {
        $values = array_merge(...array_map(fn (string $enum) => array_column($enum::cases(), 'value'), [\App\Enums\WholesaleTool::class, \App\Enums\OnlineTool::class, \App\Enums\ServiceTradeTool::class, \App\Enums\EducationTool::class, FoodTool::class]));

        $this->assertSame(count($values), count(array_unique($values)));
    }
}
