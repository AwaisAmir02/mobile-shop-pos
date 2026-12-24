<?php

namespace Tests\Feature;

use App\Actions\CourierAreas;
use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\CityDelivery;
use App\Enums\CourierTool;
use App\Enums\FoodTool;
use App\Enums\LimitKey;
use App\Enums\ShopModule;
use App\Enums\ShopScreen;
use App\Http\Middleware\EnsureShopUsesTool;
use App\Models\CourierCity;
use App\Models\CourierZone;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\BusinessCategories;
use App\Support\PlanCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** The Courier & Logistics group: its two sub-types, its tools and plan rows, its zones and cities, and that nothing leaks to other shops. */
class CourierGroupTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    public function test_signup_offers_both_sub_types(): void
    {
        $this->assertSame('Courier & Logistics', BusinessGroup::Courier->label());
        // Both go live together (owner, 2026-12-21).
        $this->assertSame([BusinessCategory::LocalCourier, BusinessCategory::CourierNetwork], BusinessGroup::Courier->signupCases());
        $this->assertContains('courier_network', BusinessGroup::signupValues());
        $this->assertSame(BusinessGroup::Courier, BusinessCategory::CourierNetwork->group());
        $this->assertSame(['Local Courier', 'Courier Network'], [BusinessCategory::LocalCourier->label(), BusinessCategory::CourierNetwork->label()]);
    }

    public function test_tool_values_clash_with_no_other_tool_and_only_couriers_have_them(): void
    {
        foreach (CourierTool::cases() as $tool) {
            $this->assertSame($tool, EnsureShopUsesTool::tool($tool->value), $tool->value);
        }
        $this->assertSame(FoodTool::Riders, EnsureShopUsesTool::tool('riders'));

        foreach (BusinessCategory::cases() as $category) {
            $expected = match ($category) {
                BusinessCategory::CourierNetwork => CourierTool::cases(),
                BusinessCategory::LocalCourier => array_values(array_filter(CourierTool::cases(), fn (CourierTool $tool) => ! in_array($tool, [...CourierTool::networkOnly(), CourierTool::ShipperPortal, CourierTool::ShipperApi], true))),
                default => [],
            };
            $this->assertSame($expected, $category->courierTools(), $category->value);
            $this->assertSame($category === BusinessCategory::LocalCourier ? [CourierTool::ShipperPortal, CourierTool::ShipperApi] : [], $category->optionalCourierTools(), $category->value);
        }
    }

    public function test_its_plans_sell_parcels_and_its_own_tools_and_nothing_of_another_group(): void
    {
        $tools = array_values(array_filter(array_map(fn ($row) => $row->key, PlanCatalogue::listFor(BusinessGroup::Courier)), fn (string $key) => str_starts_with($key, 'tool:')));
        $this->assertSame([], array_diff(array_map(fn (CourierTool $tool) => 'tool:'.$tool->value, CourierTool::cases()), $tools));

        // Staff leave is the one tool every group has (SharedTool::StaffLeave).
        $foreign = array_diff($tools, array_map(fn (CourierTool $tool) => 'tool:'.$tool->value, CourierTool::cases()), ['tool:staff_leave']);
        $this->assertSame([], array_values($foreign), 'Only its own tools.');
        $this->assertNotContains(LimitKey::SalesPerMonth, BusinessGroup::Courier->planLimits());

        $parcels = PlanCatalogue::row(BusinessGroup::Courier, 'tool:parcels');
        $this->assertSame('500 parcels a month', $parcels->amountLabel(500));
        $this->assertSame('Unlimited parcels', $parcels->amountLabel(null));
    }

    public function test_its_bills_never_count_as_sales(): void
    {
        $this->setUpCourier();
        $this->assertNotNull($this->book($this->walkInData())->sale_id);
        $this->assertSame(0, app(Entitlements::class)->usage($this->shop, LimitKey::SalesPerMonth));
    }

    public function test_a_new_courier_starts_with_zones_and_the_big_cities_marked_as_forwarded(): void
    {
        $shop = Shop::create(['name' => 'City Riders', 'business_category' => 'local_courier']);
        app(BusinessCategories::class)->applyDefaults($shop);
        $this->assertSame(CourierAreas::STARTER_ZONES, CourierZone::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('sort_order')->pluck('name')->all());
        $cities = CourierCity::withoutGlobalScopes()->where('shop_id', $shop->id)->get();
        $this->assertEqualsCanonicalizing(CourierAreas::STARTER_CITIES, $cities->pluck('name')->all());
        $this->assertTrue($cities->every(fn ($city) => $city->delivery === CityDelivery::Partner));

        $other = Shop::create(['name' => 'Mobile Zone', 'business_category' => 'mobile_electronics']);
        app(BusinessCategories::class)->applyDefaults($other);
        $this->assertSame(0, CourierZone::withoutGlobalScopes()->where('shop_id', $other->id)->count());
    }

    public function test_setup_adds_moves_and_removes_zones_and_cities(): void
    {
        $this->setUpCourier();
        $zone = CourierZone::where('name', 'Nearby cities')->sole();

        $screen = Volt::test('courier-setup.index')
            ->call('editZone')->set('zoneName', 'Within city')->call('saveZone')->assertHasErrors('zoneName')
            ->set('zoneName', 'Cantt')->call('saveZone')->assertHasNoErrors()
            ->call('editCity')->set('cityName', "Kasur, Sheikhupura\nlahore\nKasur")->set('cityDelivery', 'own')->call('saveCity')->assertHasErrors('cityZone')
            ->set('cityZone', (string) $zone->id)->call('saveCity')->assertHasNoErrors();

        // Lahore was already there and Kasur came twice.
        $this->assertSame(['Kasur', 'Sheikhupura'], $zone->cities()->orderBy('name')->pluck('name')->all());
        $this->assertSame('Within city', $this->city()->zone->name);

        $screen->call('removeZone', $zone->id);
        $this->assertTrue($zone->fresh() !== null, 'A zone with cities stays.');
        $screen->call('removeZone', CourierZone::where('name', 'Cantt')->sole()->id);
        $this->assertSame(0, CourierZone::where('name', 'Cantt')->count());

        $screen->call('editCity', $this->city('Kasur')->id)->set('cityName', 'Kasur City')->set('cityActive', false)->call('saveCity')->assertHasNoErrors();
        $this->assertFalse($this->city('Kasur City')->is_active);
    }

    public function test_the_rate_card_screen_makes_changes_and_keeps_the_one_in_use(): void
    {
        $this->setUpCourier();
        $within = $this->city()->courier_zone_id;

        Volt::test('courier-setup.index')->call('editCard')->set('card.name', 'Standard')->call('saveCard')->assertHasErrors('card.name')
            ->set('card.name', 'Bulk')->set('rates.'.$within.'.one_kg', '90')->call('saveCard')->assertHasErrors('rates')
            ->set('rates.'.$within.'.extra_kg', '40')->set('card.is_default', true)->call('saveCard')->assertHasNoErrors()
            ->call('deleteCard', $this->card->id);

        $this->assertSame(['Bulk'], \App\Models\RateCard::pluck('name')->all(), 'The old default could go once another took its place.');
    }

    public function test_only_a_courier_with_the_permission_opens_its_screens(): void
    {
        $this->setUpCourier();
        $this->get('/courier-setup')->assertOk()->assertSee('Zones &amp; cities', false);
        $this->get('/parcels')->assertOk();

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Booking', 'permissions' => ['dashboard', 'parcels']]);
        $clerk = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]);
        $this->actingAs($clerk)->get('/parcels')->assertOk();
        $this->actingAs($clerk)->get('/courier-setup')->assertForbidden();

        $shop = Shop::create(['name' => 'Mobile Zone', 'business_category' => 'mobile_electronics']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
        $this->get('/parcels')->assertNotFound();
        $this->get('/courier-setup')->assertNotFound();
        $this->assertArrayNotHasKey('Courier', ShopScreen::grouped($shop));
        $this->assertArrayNotHasKey('Courier', ShopModule::grouped($shop));
        $this->assertSame(['parcels', 'parcel-dispatch', 'cod-cash', 'parcel-setup'], array_column(ShopScreen::grouped($this->shop)['Courier'], 'value'));
    }
}
