<?php

namespace App\Enums;

use App\Models\Shop;

/**
 * What the Super Admin turns on or off for a shop: one switch per module.
 * A module is its main screen plus the permissions and settings tabs that
 * only exist for it (Edit / Cancel, Accept / Reject, its settings tab...),
 * so they can never be left on or off on their own. Roles still grant those
 * permissions one by one (ShopScreen::grouped()).
 *
 * The value is the main screen's value, which is what disabled_screens
 * stores. A module backed by a FeatureKey is switched by that feature alone.
 */
enum ShopModule: string
{
    case Dashboard = 'dashboard';
    case Products = 'products';
    case Customers = 'customers';
    case Reports = 'reports';
    case PartyLedger = 'party-ledger';
    case StockIns = 'stock-ins';
    case Buybacks = 'buybacks';
    case PurchaseOrders = 'purchase-orders';
    case Vendors = 'vendors';
    case Sales = 'sales';
    case SimSales = 'sim-sales';
    case BalanceLoads = 'balance-loads';
    case WalletLoads = 'wallet-loads';
    case Bills = 'bills';
    case Repairs = 'repairs';
    case NadraVerifications = 'nadra-verifications';
    case Udhaar = 'udhaar';
    case Expenses = 'expenses';
    case Services = 'services';
    case WhatsAppOrders = 'whatsapp-orders';
    case OnlineOrders = 'online-orders';
    case WhatsAppMessages = 'whatsapp-messages';
    case Marketing = 'marketing';
    case MarketingAds = 'marketing-ads';
    case Users = 'users';
    case ShopAccounts = 'shop-accounts';
    case CashBalances = 'cash-balances';
    case Branches = 'branches';
    case Payroll = 'payroll';
    case LedgerReports = 'ledger-reports';
    case Settings = 'settings';
    case SettingsCategories = 'settings-categories';
    case SettingsBrands = 'settings-brands';
    case SettingsPercentage = 'settings-percentage';
    case SettingsBranding = 'settings-branding';
    case SettingsIntegrations = 'settings-integrations';
    // Education group: students, attendance and fees, one switch.
    case Students = 'students';
    case Exams = 'exams';
    case Timetable = 'timetable';
    case Transport = 'transport';
    case Batches = 'batches';
    case Homework = 'homework';
    case Library = 'library';
    // Food group: orders with the kitchen display; the menu; bakery production.
    case FoodOrders = 'food-orders';
    case Menu = 'menu';
    case Production = 'production';
    case Catering = 'catering';
    // Courier group: parcels, riders, COD and setup, one switch.
    case Parcels = 'parcels';
    // Hospitals & Clinics: the front desk and the clinical records, one switch.
    case Health = 'health';

    /** @return array<int, ShopScreen> the main screen first */
    public function screens(): array
    {
        return match ($this) {
            // Bins, counts and inspections are about stock, so they go off with it.
            self::Products => [ShopScreen::Products, ShopScreen::StockAdjust, ShopScreen::Warehouse, ShopScreen::Quality],
            self::StockIns => [ShopScreen::StockIns, ShopScreen::StockInsEditCancel],
            self::Buybacks => [ShopScreen::Buybacks, ShopScreen::BuybacksCancel],
            self::PurchaseOrders => [ShopScreen::PurchaseOrders, ShopScreen::ReceiveGoods, ShopScreen::VendorInvoices, ShopScreen::VendorInvoicesApprove],
            // An agency's projects are billed through Sales, so they go off with it.
            self::Sales => [ShopScreen::Sales, ShopScreen::SalesEditCancel, ShopScreen::SalesReturns, ShopScreen::SalesViewCostPrice, ShopScreen::Promotions, ShopScreen::Projects],
            self::SimSales => [ShopScreen::SimSales, ShopScreen::SimSalesEditCancel, ShopScreen::SettingsNetworks],
            self::BalanceLoads => [ShopScreen::BalanceLoads, ShopScreen::BalanceLoadsEditCancel],
            self::WalletLoads => [ShopScreen::WalletLoads, ShopScreen::WalletLoadsEditCancel],
            self::Bills => [ShopScreen::Bills, ShopScreen::BillsEditCancel, ShopScreen::SettingsBillConfig],
            self::Repairs => [ShopScreen::Repairs, ShopScreen::RepairsEditCancel],
            self::NadraVerifications => [ShopScreen::NadraVerifications, ShopScreen::NadraVerificationsEditCancel],
            self::Expenses => [ShopScreen::Expenses, ShopScreen::ExpensesEditCancel],
            self::Services => [ShopScreen::Services, ShopScreen::ServicesEditCancel, ShopScreen::SettingsServices],
            self::WhatsAppOrders => [ShopScreen::WhatsAppOrders, ShopScreen::WhatsAppOrdersDecide],
            self::OnlineOrders => [ShopScreen::OnlineOrders, ShopScreen::OnlineOrdersDecide],
            self::Marketing => [ShopScreen::Marketing, ShopScreen::MarketingAnalytics],
            self::Payroll => [ShopScreen::Payroll, ShopScreen::PayrollRun],
            self::Branches => [ShopScreen::Branches, ShopScreen::StockTransfers],
            self::Students => [ShopScreen::Students, ShopScreen::StudentAttendance, ShopScreen::FeeVouchers, ShopScreen::FeeSetup],
            self::FoodOrders => [ShopScreen::FoodOrders, ShopScreen::Kitchen],
            self::Parcels => [ShopScreen::Parcels, ShopScreen::ParcelDispatch, ShopScreen::ParcelHubs, ShopScreen::CodCash, ShopScreen::Franchises, ShopScreen::ParcelSetup],
            self::Health => [ShopScreen::HealthDesk, ShopScreen::HealthClinical],
            default => [ShopScreen::from($this->value)],
        };
    }

    /** @return array<int, string> */
    public function screenValues(): array
    {
        return array_map(fn (ShopScreen $screen) => $screen->value, $this->screens());
    }

    public function mainScreen(): ShopScreen
    {
        return $this->screens()[0];
    }

    /** The feature that switches this module, when it has one. */
    public function feature(): ?FeatureKey
    {
        return match ($this) {
            self::PurchaseOrders => FeatureKey::PurchaseOrders,
            self::Services => FeatureKey::Services,
            self::WhatsAppOrders => FeatureKey::WhatsAppOrdering,
            self::OnlineOrders => FeatureKey::OnlineStore,
            self::WhatsAppMessages => FeatureKey::WhatsAppMessaging,
            self::MarketingAds => FeatureKey::Ads,
            self::Payroll => FeatureKey::Payroll,
            self::LedgerReports => FeatureKey::Ledger,
            self::SettingsBranding => FeatureKey::Branding,
            default => null,
        };
    }

    /**
     * Features of which at least one must be on before anyone can reach this
     * module, on top of its own switch. Mirrors the checks in the screens
     * themselves: Marketing needs WhatsApp or Social posting
     * (marketing.* abort_unless), Integrations any feature it connects
     * (settings.index tab list).
     *
     * @return array<int, FeatureKey>
     */
    public function needsAnyOf(): array
    {
        return match ($this) {
            self::Marketing => [FeatureKey::WhatsAppOrdering, FeatureKey::WhatsAppMessaging, FeatureKey::Social],
            self::SettingsIntegrations => [FeatureKey::WhatsAppOrdering, FeatureKey::WhatsAppMessaging, FeatureKey::Social, FeatureKey::Ads, FeatureKey::OnlineStore, FeatureKey::Couriers],
            default => [],
        };
    }

    /**
     * The tools of which the shop's own type must have one for this module to
     * mean anything there: a school has no batches, a restaurant no production.
     * Asked of the trade, not the plan, so a tool its plan leaves out still lists.
     *
     * @return list<EducationTool|FoodTool|CompanyTool|CourierTool|HealthTool>
     */
    public function tools(): array
    {
        return match ($this) {
            self::Students => [EducationTool::Students],
            self::Exams => [EducationTool::Exams, EducationTool::Semesters],
            self::Timetable => [EducationTool::Timetable],
            self::Transport => [EducationTool::Transport],
            self::Batches => [EducationTool::Batches],
            self::Homework => [EducationTool::Homework],
            self::Library => [EducationTool::Library],
            self::FoodOrders => [FoodTool::Orders],
            self::Menu => [FoodTool::Menu],
            self::Production => [FoodTool::Production, CompanyTool::Manufacturing],
            self::Catering => [FoodTool::Catering],
            self::Parcels => [CourierTool::Parcels],
            self::Health => [HealthTool::Patients],
            default => [],
        };
    }

    /**
     * Whether this kind of business can have it at all, whatever its switch
     * says: its type's modules (TypeProfile), its type's tools, and for a
     * module a feature switches, a feature its group's plans can include.
     * A feature already on stays listed, so it can still be turned off.
     */
    public function offeredTo(Shop $shop): bool
    {
        if ($this === self::SettingsPercentage) {
            return collect(TypeModule::COMMISSION)->contains(fn (TypeModule $module) => $shop->offersModule($module));
        }

        $tools = $this->tools();

        if ($tools !== [] && ! collect($tools)->contains(fn ($tool) => $shop->tradeUsesTool($tool))) {
            return false;
        }

        if ($this->feature() !== null && ! $shop->listsFeature($this->feature())) {
            return false;
        }

        $module = TypeModule::forScreen($this->mainScreen());

        return $module === null || $shop->offersModule($module);
    }

    public function needsLabel(): ?string
    {
        return match ($this) {
            self::Marketing => 'Needs WhatsApp or Social posting',
            self::SettingsIntegrations => 'Needs WhatsApp, Social posting, Meta ads, Online store or Courier booking',
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::PurchaseOrders => 'Purchase Orders, Goods Receipts & Vendor Invoices',
            self::OnlineOrders => 'Online Store',
            self::WhatsAppMessages => 'Customer Messages (reminders, repair ready)',
            self::MarketingAds => 'Meta Ads (spends money)',
            self::Payroll => 'Payroll (shows salaries)',
            self::LedgerReports => 'Double-Entry Ledger',
            self::SettingsBranding => 'Branding (own logo on receipts)',
            self::Students => 'School: Students, Attendance & Fees',
            self::Exams => 'School: Exams & Report Cards',
            self::Timetable => 'School: Timetable',
            self::Transport => 'School: Transport Routes',
            self::Batches => 'Academy: Batches & Teacher Fee Share',
            self::Homework => 'School: Homework Diary',
            self::Library => 'School: Library',
            self::FoodOrders => 'Food: Orders, Kitchen & Riders',
            self::Menu => 'Food: Menu & Recipes',
            self::Production => 'Production',
            self::Catering => 'Food: Catering & Events',
            self::Parcels => 'Courier: Parcels, Riders & COD',
            self::Health => 'Health: Patients, OPD, Records & Beds',
            default => $this->mainScreen()->label(),
        };
    }

    /** What the switch also covers at this shop, in words, for modules with more than one screen. */
    public function includesLabel(Shop $shop): ?string
    {
        $extra = array_filter(array_slice($this->screens(), 1), fn (ShopScreen $screen) => $screen->usedBy($shop));
        $prefix = str($this->mainScreen()->label())->before(':')->toString().': ';

        return $extra === [] ? null : 'Includes '.collect($extra)->map(fn (ShopScreen $screen) => match (true) {
            str_starts_with($screen->label(), $prefix) => substr($screen->label(), strlen($prefix)),
            str_starts_with($screen->label(), 'Settings: ') => substr($screen->label(), strlen('Settings: ')).' settings',
            default => $screen->label(),
        })->implode(', ');
    }

    public static function forScreen(ShopScreen|string $screen): ?self
    {
        static $map = null;
        $map ??= collect(self::cases())->flatMap(fn (self $module) => array_fill_keys($module->screenValues(), $module))->all();

        return $map[$screen instanceof ShopScreen ? $screen->value : $screen] ?? null;
    }

    public static function forFeature(FeatureKey $feature): ?self
    {
        return collect(self::cases())->first(fn (self $module) => $module->feature() === $feature);
    }

    /**
     * Given a shop, only what its kind of business can have (offeredTo), and
     * no group only another kind uses (School). Without one, all.
     *
     * @return array<string, array<int, self>>
     */
    public static function grouped(?Shop $shop = null): array
    {
        $groups = [
            'Core' => [self::Dashboard, self::Products, self::Customers, self::Reports, self::PartyLedger],
            'Inventory & Sales' => [self::StockIns, self::Buybacks, self::PurchaseOrders, self::Vendors, self::Sales, self::SimSales],
            'Financial Services' => [self::BalanceLoads, self::WalletLoads, self::Bills, self::Repairs, self::NadraVerifications, self::Udhaar, self::Expenses, self::Services],
            'Online Selling' => [self::WhatsAppOrders, self::OnlineOrders, self::WhatsAppMessages, self::Marketing, self::MarketingAds],
            'Administration' => [self::Users, self::ShopAccounts, self::CashBalances, self::Branches, self::Payroll, self::LedgerReports],
            'Settings' => [self::Settings, self::SettingsCategories, self::SettingsBrands, self::SettingsPercentage, self::SettingsBranding, self::SettingsIntegrations],
            'School' => [self::Students, self::Exams, self::Timetable, self::Transport, self::Batches, self::Homework, self::Library],
            'Food' => [self::FoodOrders, self::Menu, self::Production, self::Catering],
            'Courier' => [self::Parcels],
            'Health' => [self::Health],
        ];

        if ($shop !== null && ! $shop->isEducation()) {
            unset($groups['School']);
        }

        if ($shop !== null && ! $shop->isFood()) {
            unset($groups['Food']);
        }

        if ($shop !== null && ! $shop->isCourier()) {
            unset($groups['Courier']);
        }

        if ($shop !== null && ! $shop->isHealth()) {
            unset($groups['Health']);
        }

        // A factory's Production screen is the bakery's, listed under its own group (Company group P1).
        if ($shop !== null && $shop->usesTool(CompanyTool::Manufacturing)) {
            $groups['Company'] = [self::Production];
        }

        if ($shop !== null) {
            $groups = array_filter(array_map(fn (array $modules) => array_values(array_filter($modules, fn (self $module) => $module->offeredTo($shop))), $groups));
        }

        return $groups;
    }
}
