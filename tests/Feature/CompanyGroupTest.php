<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\FoodTool;
use App\Enums\ServiceTradeTool;
use App\Enums\FeatureKey;
use App\Enums\WholesaleTool;
use App\Models\MainCategory;
use App\Models\Scopes\ShopScope;
use App\Models\ServiceCategory;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The Company group's sub-types, tools, combinations, defaults and screen gating, and that nothing leaks to other shops. */
class CompanyGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_group_offers_manufacturer_importer_and_agency(): void
    {
        $this->assertSame([BusinessCategory::Manufacturer, BusinessCategory::TradingCompany, BusinessCategory::Agency], BusinessGroup::Company->signupCases());
        $this->assertSame('company', BusinessGroup::Company->slug());

        foreach (BusinessGroup::Company->signupCases() as $category) {
            $this->assertSame(BusinessGroup::Company, $category->group());
        }
    }

    public function test_company_tool_values_never_clash_with_another_groups_tools(): void
    {
        $others = array_merge(
            array_column(WholesaleTool::cases(), 'value'),
            array_column(\App\Enums\OnlineTool::cases(), 'value'),
            array_column(ServiceTradeTool::cases(), 'value'),
            array_column(\App\Enums\EducationTool::cases(), 'value'),
            array_column(FoodTool::cases(), 'value'),
        );

        foreach (CompanyTool::cases() as $tool) {
            $this->assertNotContains($tool->value, $others, $tool->name);
        }
    }

    public function test_each_sub_type_gets_its_own_tools(): void
    {
        $this->assertSame([CompanyTool::Manufacturing, CompanyTool::ProductionPlanning, CompanyTool::Warehouse, CompanyTool::Quality, CompanyTool::Capacity, CompanyTool::Maintenance, CompanyTool::Quotations, CompanyTool::ClientWithholding], BusinessCategory::Manufacturer->companyTools());
        $this->assertSame([CompanyTool::Quotations, CompanyTool::ClientWithholding, CompanyTool::Imports, CompanyTool::Warehouse, CompanyTool::Quality], BusinessCategory::TradingCompany->companyTools());
        $this->assertSame([CompanyTool::Quotations, CompanyTool::Proposals, CompanyTool::Projects, CompanyTool::Tasks, CompanyTool::Deliverables, CompanyTool::ClientPortal, CompanyTool::Retainers, CompanyTool::ClientWithholding], BusinessCategory::Agency->companyTools());

        foreach (BusinessCategory::cases() as $category) {
            if ($category->group() !== BusinessGroup::Company) {
                $this->assertSame([], $category->companyTools(), $category->value);
            }
        }
    }

    public function test_an_importer_trades_like_a_trader_and_a_manufacturer_takes_orders(): void
    {
        $this->assertSame(BusinessCategory::Trader->wholesaleTools(), BusinessCategory::TradingCompany->wholesaleTools());
        $this->assertSame([WholesaleTool::Cheques, WholesaleTool::PurchaseReturns, WholesaleTool::BonusQuantity, WholesaleTool::SalesOrders], BusinessCategory::Manufacturer->wholesaleTools());
        $this->assertSame([], BusinessCategory::Agency->wholesaleTools());
    }

    public function test_an_agency_borrows_service_tools_and_a_factory_borrows_attendance(): void
    {
        $this->assertSame([ServiceTradeTool::ServiceMenu, ServiceTradeTool::Deposits, ServiceTradeTool::ClientNotes, ServiceTradeTool::StaffAttendance], BusinessCategory::Agency->serviceTradeTools());
        $this->assertSame([ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric], BusinessCategory::Manufacturer->serviceTradeTools());
        $this->assertSame([ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric], BusinessCategory::TradingCompany->serviceTradeTools());

        $agency = Shop::create(['name' => 'Pixel House', 'business_category' => 'agency']);
        $this->assertTrue($agency->usesTool(ServiceTradeTool::ServiceMenu));
        $this->assertTrue($agency->usesTool(CompanyTool::Retainers));
        $this->assertFalse($agency->usesTool(CompanyTool::Manufacturing));
        $this->assertFalse($agency->usesTool(ServiceTradeTool::Appointments));
        $this->assertFalse($agency->keepsStock(), 'An agency sells time, not stock.');
    }

    public function test_a_manufacturer_that_also_imports_gets_both_and_nothing_else_combines(): void
    {
        $this->assertSame([BusinessCategory::TradingCompany], BusinessCategory::Manufacturer->combinesWith());
        $this->assertSame([BusinessCategory::Manufacturer], BusinessCategory::TradingCompany->combinesWith());
        $this->assertSame([], BusinessCategory::Agency->combinesWith());

        $shop = Shop::create(['name' => 'Steel & Trade', 'business_category' => 'manufacturer', 'business_addons' => ['trading_company', 'agency', 'bakery']]);

        $this->assertSame([BusinessCategory::TradingCompany], $shop->businessAddons());
        $this->assertTrue($shop->usesTool(CompanyTool::Manufacturing));
        $this->assertTrue($shop->usesTool(WholesaleTool::Contra), 'The importer side brings a trader\'s contra.');
        $this->assertFalse($shop->usesTool(CompanyTool::Retainers));
        $this->assertFalse($shop->usesTool(FoodTool::Production), 'A factory is not a bakery.');
    }

    #[DataProvider('stockCompanies')]
    public function test_a_new_factory_or_importer_starts_with_its_own_categories_and_weighed_quantities(string $category, array $expected): void
    {
        $shop = Shop::create(['name' => 'New '.$category, 'business_category' => $category]);
        app(BusinessCategories::class)->applyDefaults($shop);
        $shop->refresh();

        $names = MainCategory::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->pluck('name')->all();
        $this->assertEqualsCanonicalizing($expected, $names);
        $this->assertTrue($shop->measured_units_enabled, 'Materials go by the kg, litre and metre.');
        $this->assertTrue($shop->isCompany());
    }

    public static function stockCompanies(): array
    {
        return ['manufacturer' => ['manufacturer', ['Raw material', 'Packing', 'Finished goods']], 'importer' => ['trading_company', ['General']]];
    }

    public function test_a_new_agency_starts_with_service_categories_and_no_stock_categories(): void
    {
        $shop = Shop::create(['name' => 'Pixel House', 'business_category' => 'agency']);
        app(BusinessCategories::class)->applyDefaults($shop);

        $this->assertSame(['Design', 'Development', 'Marketing'], ServiceCategory::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->orderBy('id')->pluck('name')->all());
        $this->assertFalse(MainCategory::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->where('name', 'Raw material')->exists());
    }

    public function test_the_group_is_priced_with_barcode_purchase_orders_and_whatsapp_ordering(): void
    {
        $features = BusinessGroup::Company->planFeatures();

        foreach ([FeatureKey::Barcode, FeatureKey::PurchaseOrders, FeatureKey::WhatsAppOrdering] as $feature) {
            $this->assertContains($feature, $features);
        }
    }

    public function test_production_opens_for_a_bakery_or_a_manufacturer_but_not_an_importer(): void
    {
        foreach (['manufacturer' => 200, 'bakery' => 200, 'trading_company' => 404, 'agency' => 404] as $category => $status) {
            $shop = Shop::create(['name' => 'Shop '.$category, 'business_category' => $category]);
            $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
            $this->get('/production')->assertStatus($status);
            $this->get('/reports/manufacturing')->assertStatus($category === 'manufacturer' ? 200 : 404);
        }
    }

    public function test_quotations_open_for_every_company_and_no_other_shop(): void
    {
        foreach (['manufacturer' => 200, 'trading_company' => 200, 'agency' => 200, 'kiryana' => 404, 'distributor' => 404] as $category => $status) {
            $shop = Shop::create(['name' => 'Shop '.$category, 'business_category' => $category]);
            $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
            $this->get('/quotations')->assertStatus($status);
            $status === 200
                ? $this->get('/dashboard')->assertSee(route('quotations.index'), false)
                : $this->get('/dashboard')->assertDontSee(route('quotations.index'), false);
        }
    }

    public function test_an_agency_opens_its_own_screens_and_other_shops_get_none(): void
    {
        $agency = Shop::create(['name' => 'Pixel House', 'business_category' => 'agency']);
        $this->actingAs(User::factory()->create(['shop_id' => $agency->id, 'is_owner' => true]));

        foreach (['/quotations', '/projects', '/retainers'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/production')->assertNotFound();
        $this->get('/dashboard')->assertSee(route('retainers.index'), false)->assertSee(route('projects.index'), false);

        foreach (['manufacturer', 'kiryana'] as $category) {
            $shop = Shop::create(['name' => 'Shop '.$category, 'business_category' => $category]);
            $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
            $this->get('/projects')->assertNotFound();
            $this->get('/retainers')->assertNotFound();
            $this->get('/dashboard')->assertDontSee(route('retainers.index'), false);
        }
    }

    public function test_a_company_records_its_clients_business_and_tax_numbers_but_no_credit_terms(): void
    {
        $shop = Shop::create(['name' => 'Pixel House', 'business_category' => 'agency']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));

        \Livewire\Volt\Volt::test('customers.index')->call('openCreate')->assertSee('data-business-fields', false)->assertDontSee('data-credit-fields', false)
            ->set('name', 'Sana Malik')->set('business_name', 'Bright Foods')->set('ntn', '7654321-0')->set('strn', '1234')->set('credit_limit', '50000')
            ->call('save')->assertHasNoErrors();

        $client = \App\Models\Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->sole();
        $this->assertSame(['Bright Foods', '7654321-0', '1234', null], [$client->business_name, $client->ntn, $client->strn, $client->credit_limit]);
    }

    public function test_a_factory_lists_production_under_company_and_a_shop_never_does(): void
    {
        $factory = Shop::create(['name' => 'Steel Works', 'business_category' => 'manufacturer']);
        $this->assertSame([\App\Enums\ShopScreen::Production], \App\Enums\ShopScreen::grouped($factory)['Company']);
        $this->assertSame([\App\Enums\ShopModule::Production], \App\Enums\ShopModule::grouped($factory)['Company']);
        $this->assertArrayNotHasKey('Food', \App\Enums\ShopScreen::grouped($factory));
        $this->assertArrayNotHasKey('Company', \App\Enums\ShopScreen::grouped(Shop::create(['name' => 'Store', 'business_category' => 'kiryana'])));
        $this->assertSame('Production', \App\Enums\ShopScreen::Production->label());

        $this->actingAs(User::factory()->create(['shop_id' => $factory->id, 'is_owner' => true]));
        $this->get('/dashboard')->assertSee(route('production.index'), false)->assertSee('Made from materials, into stock');
    }
}
