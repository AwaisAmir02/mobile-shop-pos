<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory as Type;
use App\Enums\ShopScreen;
use App\Enums\ShopTerm;
use App\Enums\TypeModule;
use App\Models\Shop;
use App\Models\User;
use App\Support\TwoFactor;
use App\Support\TypeProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The exact set every business type gets: its modules, starter categories,
 * words, menu and Settings tabs (App\Support\TypeProfile). A new type fails
 * here until its row is written, so it can't inherit a mobile shop's screens
 * by accident.
 */
class TypeProfileTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = ['sales', 'stock', 'promotions'];

    private const COUNTER = ['balance-loads', 'wallet-loads', 'bills'];

    /** Settings tabs every owner has, with the stock ones and the rest added per type. */
    private const TABS = ['shop-accounts', 'roles', 'profile'];

    private const STOCK_TABS = ['accessory-categories', 'returns'];

    /** @return array<string, array{has: list<string>, on?: list<string>, optional?: list<string>, with?: array<string, string>, categories: list<string>, terms?: array<string, string>, tabs: list<string>, menu: list<string>}> */
    private static function expected(): array
    {
        $wholesale = ['udhaar' => 'Receivables', 'vendors' => 'Suppliers', 'vendor' => 'Supplier'];
        $clients = ['customers' => 'Clients', 'customer' => 'Client'];
        $food = fn (string $products) => ['udhaar' => 'Balance Due', 'products' => $products, 'vendors' => 'Suppliers', 'vendor' => 'Supplier'];
        $company = ['udhaar' => 'Receivables', 'products' => 'Materials & Goods', 'sales' => 'Invoices'];
        $school = fn (string $section) => ['customers' => 'Families', 'customer' => 'Family', 'udhaar' => 'Fee Dues', 'sales' => 'Bookshop Sales', 'school_section' => $section, 'enquiries_hint' => 'Asked, not admitted yet'];
        $fitness = ['customers' => 'Members & Clients', 'customer' => 'Client', 'appointments' => 'Sessions', 'udhaar' => 'Fees Due'];
        $beauty = [...$clients, 'sales' => 'Billing', 'udhaar' => 'Balance Due'];
        $shopTabs = [...self::TABS, ...self::STOCK_TABS, 'sales-tax'];
        $base = ['Branches', 'Expenses', 'Party Ledger', 'Cash & Balances', 'Reports', 'Team', 'Settings', 'Plan & Usage', 'Help & Support', 'Dashboard'];

        // Retail shops' own tools (RetailTool): My Shift in the menu, Shifts & loyalty in Settings.
        $retailTabs = [...$shopTabs, 'shifts-loyalty'];
        $retailMenu = [...$base, 'Sales', 'Promotions', 'Customers', 'Udhaar', 'Products', 'Stock In', 'Vendors', 'Get a Website', 'My Shift'];
        $wholesaleMenu = [...$base, 'Sales', 'Promotions', 'Customers', 'Receivables', 'Products', 'Stock In', 'Suppliers', 'Cheques', 'Purchase Suggestions', 'Get a Website'];
        $onlineMenu = [...$base, 'Sales', 'Promotions', 'Customers', 'Payments Due', 'Products', 'Stock In', 'Vendors', 'Shipments', 'Courier Payouts', 'Get a Website'];
        $beautyMenu = [...$base, 'Billing', 'Promotions', 'Clients', 'Balance Due', 'Appointments', 'Members', 'Online Booking', 'Gift Vouchers', 'Broadcasts', 'Service Menu', 'Staff', 'Get a Website'];
        $fitnessMenu = [...$base, 'Sales', 'Promotions', 'Members & Clients', 'Fees Due', 'Sessions', 'Members', 'Online Booking', 'Check-ins', 'Broadcasts', 'Service Menu', 'Staff', 'Get a Website'];
        $schoolMenu = [...$base, 'Bookshop Sales', 'Families', 'Fee Dues', 'Enquiries', 'Students', 'Attendance', 'Fee Vouchers', 'Exams', 'Homework', 'Library',
            'Timetable', 'Transport', 'Staff Attendance'];
        $foodMenu = [...$base, 'Customers', 'Balance Due', 'Food Orders', 'Menu', 'Food Reports', 'Food Setup', 'Staff Attendance', 'Stock In', 'Suppliers', 'Get a Website'];
        $companyMenu = [...$base, 'Invoices', 'Customers', 'Receivables', 'Enquiries', 'Quotations', 'Staff Attendance', 'Materials & Goods', 'Stock In', 'Vendors', 'Cheques', 'Get a Website'];
        // Hospitals & Clinics: bills on payer accounts, stock only for the dispensary.
        $clinic = ['has' => ['sales'], 'optional' => ['stock'], 'with' => ['promotions' => 'stock'], 'categories' => ['Medicines', 'Consumables'],
            'terms' => ['customers' => 'Payer Accounts', 'customer' => 'Payer', 'udhaar' => 'Dues', 'sales' => 'Bills'], 'tabs' => [...self::TABS, 'modules', 'sales-tax'],
            'menu' => [...$base, 'Bills', 'Payer Accounts', 'Dues', 'Patients', 'OPD', 'Lab', 'Dispensary', 'Panel Claims', 'Health Setup',
                'Online Booking', 'Service Menu', 'Staff', 'Get a Website']];
        $courier = ['has' => [], 'optional' => ['stock'], 'with' => ['sales' => 'stock', 'promotions' => 'stock'], 'categories' => ['Packing material'],
            'terms' => ['customers' => 'Shippers', 'customer' => 'Shipper', 'udhaar' => 'Receivables', 'sales' => 'Counter Sales'], 'tabs' => [...self::TABS, 'sales-tax', 'modules', 'integrations'],
            'menu' => [...$base, 'Shippers', 'Receivables', 'Parcels', 'Pickups', 'Run Sheets', 'Partner Couriers', 'COD Cash', 'Shipper Invoices', 'Courier Setup', 'Get a Website']];
        $online = ['has' => self::SHOP, 'categories' => ['General'], 'terms' => ['udhaar' => 'Payments Due'], 'tabs' => [...$shopTabs, 'integrations'], 'menu' => $onlineMenu];
        $schoolSet = ['has' => ['sales'], 'optional' => ['stock'], 'with' => ['promotions' => 'stock'], 'categories' => ['Books', 'Uniforms', 'Stationery'], 'tabs' => [...self::TABS, 'modules'], 'menu' => $schoolMenu];
        $salonSet = ['has' => ['sales', 'promotions'], 'optional' => ['stock'], 'tabs' => [...self::TABS, 'sales-tax', 'modules']];
        $kitchenSet = ['has' => ['stock'], 'optional' => ['sales'], 'with' => ['promotions' => 'sales'], 'categories' => ['Ingredients', 'Drinks'], 'terms' => $food('Ingredients & Stock'), 'tabs' => [...self::TABS, ...self::STOCK_TABS, 'modules']];

        return [
            'mobile_electronics' => [
                'has' => [...self::SHOP, 'brands', 'buybacks'], 'on' => ['balance-loads', 'wallet-loads', 'sim-sales', 'bills', 'nadra', 'repairs'],
                'categories' => [], 'tabs' => [...$retailTabs, 'modules', 'brands', 'networks', 'bills', 'percentage'],
                'menu' => [...$retailMenu, 'Repairs', 'Used Phone Buyback', 'Wallet Loads', 'NADRA Verification', 'SIM Sale', 'Balance Loads', 'Bills'],
            ],
            'kiryana' => ['has' => self::SHOP, 'optional' => self::COUNTER, 'categories' => ['Grocery', 'Household'], 'tabs' => [...$retailTabs, 'modules'], 'menu' => $retailMenu],
            'pharmacy' => ['has' => self::SHOP, 'categories' => ['Medicines', 'Personal care'], 'terms' => ['products' => 'Medicines & Products'], 'tabs' => $retailTabs,
                'menu' => array_map(fn ($label) => $label === 'Products' ? 'Medicines & Products' : $label, $retailMenu)],
            'clothing' => ['has' => self::SHOP, 'categories' => ['Men', 'Women', 'Kids'], 'tabs' => $retailTabs, 'menu' => [...$retailMenu, 'Alterations', 'Layaway']],
            'other' => ['has' => self::SHOP, 'optional' => self::COUNTER, 'categories' => ['General'], 'tabs' => [...$retailTabs, 'modules'], 'menu' => $retailMenu],

            'wholesaler' => ['has' => self::SHOP, 'categories' => ['General'], 'terms' => $wholesale, 'tabs' => $shopTabs, 'menu' => $wholesaleMenu],
            'trader' => ['has' => self::SHOP, 'categories' => ['General'], 'terms' => $wholesale, 'tabs' => $shopTabs, 'menu' => $wholesaleMenu],
            'distributor' => ['has' => self::SHOP, 'categories' => ['General'], 'terms' => [...$wholesale, 'customers' => 'Shops & Dealers', 'customer' => 'Shop / Dealer'], 'tabs' => $shopTabs,
                'menu' => [...array_diff($wholesaleMenu, ['Customers']), 'Shops & Dealers', 'Orders', 'My Route', 'Enquiries', 'Routes', 'Schemes']],

            'social_seller' => $online,
            'daraz_seller' => $online,
            'online_brand' => $online,
            // The old catch-all, kept for shops that have it: no courier or Daraz tools unless they pick one of the three above.
            'online_seller' => [...$online, 'tabs' => $shopTabs, 'menu' => array_diff($onlineMenu, ['Shipments', 'Courier Payouts'])],

            'salon' => [...$salonSet, 'categories' => ['Retail products'], 'terms' => $beauty, 'menu' => $beautyMenu],
            'spa' => [...$salonSet, 'categories' => ['Retail products'], 'terms' => $beauty, 'menu' => $beautyMenu],
            'gym' => [...$salonSet, 'categories' => ['Supplements', 'Accessories'], 'terms' => $fitness, 'menu' => $fitnessMenu],
            'personal_training' => [...$salonSet, 'categories' => ['Supplements', 'Accessories'], 'terms' => $fitness, 'menu' => $fitnessMenu],
            'repair_workshop' => ['has' => self::SHOP, 'categories' => ['Spare parts'], 'terms' => ['products' => 'Parts', 'sales' => 'Billing'], 'tabs' => $shopTabs,
                'menu' => [...$base, 'Billing', 'Promotions', 'Customers', 'Udhaar', 'Job Cards', 'Maintenance Contracts', 'Service Menu', 'Parts', 'Stock In', 'Vendors', 'Staff', 'Get a Website']],

            'school' => [...$schoolSet, 'terms' => $school('School')],
            'college' => [...$schoolSet, 'terms' => $school('College'), 'menu' => [...$schoolMenu, 'Semesters']],
            'academy' => [...$schoolSet, 'terms' => $school('Academy'), 'menu' => [...array_diff($schoolMenu, ['Timetable', 'Transport']), 'Batches']],

            'restaurant' => [...$kitchenSet, 'menu' => [...$foodMenu, 'Ingredients & Stock', 'Kitchen', 'Riders', 'Reservations', 'Platform Orders']],
            'home_kitchen' => [...$kitchenSet, 'menu' => [...$foodMenu, 'Ingredients & Stock', 'Kitchen', 'Riders', 'Platform Orders', 'Tiffin Plans']],
            'bakery' => ['has' => self::SHOP, 'categories' => ['Bakery', 'Sweets'], 'terms' => $food('Items & Ingredients'), 'tabs' => [...self::TABS, ...self::STOCK_TABS],
                'menu' => [...$foodMenu, 'Sales', 'Promotions', 'Items & Ingredients', 'Riders', 'Production', 'Cake Orders', 'Platform Orders', 'Purchase Suggestions', 'Standing Orders']],
            'catering' => [...$kitchenSet, 'terms' => [...$food('Ingredients & Stock'), ...$clients],
                'menu' => [...array_diff($foodMenu, ['Customers']), 'Clients', 'Ingredients & Stock', 'Catering', 'Purchase Suggestions']],

            'manufacturer' => ['has' => ['sales', 'stock'], 'categories' => ['Raw material', 'Packing', 'Finished goods'], 'terms' => $company, 'tabs' => $shopTabs,
                'menu' => [...$companyMenu, 'Orders', 'Production', 'Work Orders', 'Purchase Suggestions', 'Warehouse', 'Quality', 'Capacity', 'Maintenance']],
            'trading_company' => ['has' => ['sales', 'stock'], 'categories' => ['General'], 'terms' => $company, 'tabs' => $shopTabs, 'menu' => [...$companyMenu, 'Warehouse', 'Quality']],
            'agency' => ['has' => ['sales'], 'optional' => ['stock'], 'with' => ['promotions' => 'stock'], 'categories' => [], 'terms' => [...$clients, 'sales' => 'Invoices', 'udhaar' => 'Receivables', 'service_menu' => 'Services'], 'tabs' => [...self::TABS, 'sales-tax', 'modules'],
                'menu' => [...array_diff($companyMenu, ['Customers', 'Materials & Goods', 'Stock In', 'Vendors', 'Cheques']), 'Clients', 'Proposals', 'Projects', 'Tasks', 'Timesheets', 'Staff', 'Retainers', 'Services']],

            'clinic' => $clinic,
            // A hospital's owner doesn't open clinical records until they switch it on, so no Lab or Dispensary.
            'hospital' => [...$clinic, 'menu' => [...array_diff($clinic['menu'], ['Lab', 'Dispensary']), 'Beds', 'CSSD', 'Emergency', 'Theatre']],

            'local_courier' => $courier,
            'courier_network' => ['menu' => [...$courier['menu'], 'Hubs & Bags', 'Franchises']] + $courier,
        ];
    }

    /** @return array<string, array{string}> */
    public static function types(): array
    {
        return collect(Type::cases())->mapWithKeys(fn (Type $type) => [$type->value => [$type->value]])->all();
    }

    private function owner(?string $type): User
    {
        $shop = Shop::create(['name' => 'Shop '.$type, 'business_category' => $type]);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);

        // A clinic's owner opens clinical records, so signs in with the second step too.
        $this->withSession([TwoFactor::SESSION_KEY => $owner->id]);

        return $owner;
    }

    public function test_every_business_type_has_its_expected_set_written_here(): void
    {
        $this->assertEqualsCanonicalizing(array_column(Type::cases(), 'value'), array_keys(self::expected()));
    }

    #[DataProvider('types')]
    public function test_a_type_has_exactly_its_modules_categories_and_words(string $type): void
    {
        $expected = self::expected()[$type];
        $profile = TypeProfile::for(Type::from($type));
        $values = fn (array $modules) => array_map(fn (TypeModule $module) => $module->value, $modules);

        $this->assertEqualsCanonicalizing($expected['has'], $values($profile->has));
        $this->assertEqualsCanonicalizing($expected['on'] ?? [], $values($profile->on));
        $this->assertEqualsCanonicalizing($expected['optional'] ?? [], $values($profile->optional));
        $this->assertSame($expected['with'] ?? [], array_map(fn (TypeModule $module) => $module->value, $profile->with));
        $this->assertSame($expected['categories'], $profile->categories);

        $terms = $expected['terms'] ?? [];
        $actual = $profile->terms;
        ksort($terms);
        ksort($actual);
        $this->assertSame($terms, $actual);

        // SIM sales, NADRA and phone repairs are a mobile shop's alone, not even to switch on.
        foreach ([TypeModule::SimSales, TypeModule::Nadra, TypeModule::Repairs, TypeModule::Buybacks, TypeModule::Brands] as $module) {
            $this->assertSame($type === 'mobile_electronics', $profile->mode($module) !== null, $module->value);
        }
    }

    #[DataProvider('types')]
    public function test_a_type_sees_exactly_its_menu_and_settings_tabs(string $type): void
    {
        $expected = self::expected()[$type];
        $html = $this->actingAs($this->owner($type))->get(route('settings.index'))->assertOk()->getContent();

        preg_match('/<aside.*?<\/aside>/s', $html, $aside);
        preg_match_all('/data-nav-item\s+title="([^"]+)"/', $aside[0], $menu);
        preg_match_all("/setTab\('([a-z-]+)'\)/", html_entity_decode($html), $tabs);

        $sorted = function (array $list) {
            $list = array_values(array_unique(array_map(fn ($item) => html_entity_decode($item), $list)));
            sort($list);

            return $list;
        };

        $this->assertSame($sorted($expected['menu']), $sorted($menu[1]));
        $this->assertSame($sorted($expected['tabs']), $sorted($tabs[1]));
    }

    #[DataProvider('types')]
    public function test_a_types_roles_list_only_what_it_uses(string $type): void
    {
        $shop = $this->owner($type)->shop;
        $listed = collect(ShopScreen::grouped($shop))->flatten();

        foreach ([ShopScreen::SimSales, ShopScreen::NadraVerifications, ShopScreen::Repairs, ShopScreen::SettingsBrands, ShopScreen::Buybacks] as $screen) {
            $this->assertSame($type === 'mobile_electronics', $listed->contains($screen), $screen->value);
        }

        $this->assertSame($shop->showsModule(TypeModule::Stock), $listed->contains(ShopScreen::StockIns));
        $this->assertSame(ShopTerm::Udhaar->for($shop), ShopScreen::Udhaar->labelFor($shop));
    }

    public function test_a_shop_with_no_type_is_a_mobile_shop(): void
    {
        $this->assertSame(TypeProfile::for(Type::MobileElectronics), TypeProfile::forShop($this->owner(null)->shop));
    }
}
