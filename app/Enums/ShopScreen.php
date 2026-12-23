<?php

namespace App\Enums;

use App\Models\Shop;

enum ShopScreen: string
{
    case Dashboard = 'dashboard';
    case Products = 'products';
    // Adjust stock with a reason (Round A): staff need it granted, as with Sales: Edit / Cancel.
    case StockAdjust = 'stock-adjust';
    case StockIns = 'stock-ins';
    case Vendors = 'vendors';
    case Customers = 'customers';
    case Sales = 'sales';
    case SalesEditCancel = 'sales-edit-cancel';
    case SalesViewCostPrice = 'sales-view-cost-price';
    case SalesReturns = 'sales-returns';
    case Promotions = 'promotions';
    case SimSales = 'sim-sales';
    case Udhaar = 'udhaar';
    case BalanceLoads = 'balance-loads';
    case WalletLoads = 'wallet-loads';
    case ShopAccounts = 'shop-accounts';
    case Bills = 'bills';
    case BillsEditCancel = 'bills-edit-cancel';
    case Repairs = 'repairs';
    case RepairsEditCancel = 'repairs-edit-cancel';
    case NadraVerifications = 'nadra-verifications';
    case NadraVerificationsEditCancel = 'nadra-verifications-edit-cancel';
    case Expenses = 'expenses';
    case ExpensesEditCancel = 'expenses-edit-cancel';
    case StockInsEditCancel = 'stock-ins-edit-cancel';
    case WalletLoadsEditCancel = 'wallet-loads-edit-cancel';
    case BalanceLoadsEditCancel = 'balance-loads-edit-cancel';
    case SimSalesEditCancel = 'sim-sales-edit-cancel';
    case Settings = 'settings';
    case Reports = 'reports';
    case Users = 'users';
    case PartyLedger = 'party-ledger';
    case SettingsCategories = 'settings-categories';
    case SettingsNetworks = 'settings-networks';
    case SettingsBillConfig = 'settings-bill-config';
    case SettingsPercentage = 'settings-percentage';
    case SettingsBrands = 'settings-brands';
    case SettingsBranding = 'settings-branding';
    case Services = 'services';
    case ServicesEditCancel = 'services-edit-cancel';
    case SettingsServices = 'settings-services';
    case WhatsAppOrders = 'whatsapp-orders';
    case WhatsAppOrdersDecide = 'whatsapp-orders-decide';
    case SettingsIntegrations = 'settings-integrations';
    case WhatsAppMessages = 'whatsapp-messages';
    case Marketing = 'marketing';
    case MarketingAnalytics = 'marketing-analytics';
    case MarketingAds = 'marketing-ads';
    case Branches = 'branches';
    // Round B, B2: moving stock between branches, only with stock per branch.
    case StockTransfers = 'stock-transfers';
    case PurchaseOrders = 'purchase-orders';
    case ReceiveGoods = 'receive-goods';
    case VendorInvoices = 'vendor-invoices';
    case VendorInvoicesApprove = 'vendor-invoices-approve';
    case Payroll = 'payroll';
    case PayrollRun = 'payroll-run';
    case LedgerReports = 'ledger-reports';
    case OnlineOrders = 'online-orders';
    case OnlineOrdersDecide = 'online-orders-decide';
    case CashBalances = 'cash-balances';
    case Buybacks = 'buybacks';
    case BuybacksCancel = 'buybacks-cancel';
    // Education group: listed only for schools and academies (grouped()).
    case Students = 'students';
    case StudentAttendance = 'student-attendance';
    case FeeVouchers = 'fee-vouchers';
    case FeeSetup = 'fee-setup';
    case Exams = 'exams';
    case Timetable = 'timetable';
    case Transport = 'transport';
    case Batches = 'batches';
    case Homework = 'homework';
    case Library = 'library';
    // Food group: listed only for food businesses (grouped()).
    case FoodOrders = 'food-orders';
    case Kitchen = 'kitchen';
    case Menu = 'menu';
    case Production = 'production';
    case Catering = 'catering';
    // Agencies: the work on projects without the money on them, which stays with Sales (App\Support\ProjectScope).
    case Projects = 'projects';
    // Factories and trading companies with warehouse management.
    case Warehouse = 'warehouse';
    // Factories and trading companies inspecting what arrives and what they make.
    case Quality = 'quality';
    // Courier group: listed only for courier companies (grouped()). A rider has none of these: the
    // rider's phone login opens its own screen and nothing else (User::$is_rider).
    case Parcels = 'parcels';
    case ParcelDispatch = 'parcel-dispatch';
    /** Courier networks only: bags and trips between branches. */
    case ParcelHubs = 'parcel-hubs';
    case Franchises = 'franchises';
    case CodCash = 'cod-cash';
    case ParcelSetup = 'parcel-setup';
    // Hospitals & Clinics: listed only for health businesses (grouped()). Two permissions on purpose: the front
    // desk registers, books and bills without reading a chart; clinical access opens the records themselves.
    case HealthDesk = 'health-desk';
    case HealthClinical = 'health-clinical';

    public function label(): string
    {
        return match ($this) {
            self::Dashboard => 'Dashboard',
            self::Products => 'Products',
            self::StockAdjust => 'Products: Adjust Stock',
            self::StockIns => 'Stock In',
            self::Vendors => 'Vendors',
            self::Customers => 'Customers',
            self::Sales => 'Sales',
            self::SalesEditCancel => 'Sales: Edit / Cancel',
            self::SalesReturns => 'Sales: Returns',
            self::Promotions => 'Promotions',
            self::SalesViewCostPrice => 'Sales: View Cost Price',
            self::SimSales => 'SIM Sale',
            self::Udhaar => 'Udhaar',
            self::BalanceLoads => 'Balance Loads',
            self::WalletLoads => 'Wallet Loads',
            self::ShopAccounts => 'Shop Accounts',
            self::Bills => 'Bills',
            self::BillsEditCancel => 'Bills: Edit / Cancel',
            self::Repairs => 'Repairs',
            self::RepairsEditCancel => 'Repairs: Edit / Cancel',
            self::NadraVerifications => 'NADRA Verification',
            self::NadraVerificationsEditCancel => 'NADRA Verification: Edit / Cancel',
            self::Expenses => 'Expenses',
            self::ExpensesEditCancel => 'Expenses: Edit / Cancel',
            self::StockInsEditCancel => 'Stock In: Edit / Cancel',
            self::WalletLoadsEditCancel => 'Wallet Loads: Edit / Cancel',
            self::BalanceLoadsEditCancel => 'Balance Loads: Edit / Cancel',
            self::SimSalesEditCancel => 'SIM Sale: Edit / Cancel',
            self::Settings => 'Settings',
            self::Reports => 'Reports',
            self::Users => 'Users & Roles',
            self::PartyLedger => 'Party Ledger',
            self::SettingsCategories => 'Settings: Categories',
            self::SettingsNetworks => 'Settings: Networks',
            self::SettingsBillConfig => 'Settings: Bill Providers',
            self::SettingsPercentage => 'Settings: Percentage',
            self::SettingsBrands => 'Settings: Brands',
            self::SettingsBranding => 'Settings: Branding',
            self::Services => 'Services',
            self::ServicesEditCancel => 'Services: Edit / Cancel',
            self::SettingsServices => 'Settings: Services',
            self::WhatsAppOrders => 'WhatsApp Orders',
            self::WhatsAppOrdersDecide => 'WhatsApp Orders: Accept / Reject',
            self::SettingsIntegrations => 'Settings: Integrations',
            self::WhatsAppMessages => 'Customer Messages (reminders, repair ready)',
            self::Marketing => 'Marketing: Posts, Reviews & QR codes',
            self::MarketingAnalytics => 'Marketing: Overview & analytics',
            self::MarketingAds => 'Marketing: Meta ads (spends money)',
            self::Branches => 'Branches',
            self::StockTransfers => 'Branches: Stock Transfers',
            self::PurchaseOrders => 'Purchase Orders',
            self::ReceiveGoods => 'Receive Goods',
            self::VendorInvoices => 'Vendor Invoices: Record',
            self::VendorInvoicesApprove => 'Vendor Invoices: Approve, Dispute & Pay',
            self::Payroll => 'Payroll: Employees, Advances & History (shows salaries)',
            self::PayrollRun => 'Payroll: Run Payroll (pays salaries)',
            self::LedgerReports => 'Ledger Reports (shows all the shop\'s finances)',
            self::OnlineOrders => 'Online Store Orders',
            self::OnlineOrdersDecide => 'Online Store Orders: Accept / Reject',
            self::CashBalances => 'Cash & Balances (shows the shop\'s cash and account balances)',
            self::Buybacks => 'Used Phone Buyback',
            self::BuybacksCancel => 'Used Phone Buyback: Cancel',
            self::Students => 'Students & Classes',
            self::StudentAttendance => 'Student Attendance',
            self::FeeVouchers => 'Fees: Vouchers, Collection & Defaulters',
            self::FeeSetup => 'Fees: Setup, Issue, Fines & Concessions',
            self::Exams => 'Exams: Marks, Results & Report Cards',
            self::Timetable => 'Timetable',
            self::Transport => 'Transport Routes',
            self::Batches => 'Batches & Teacher Fee Share',
            self::Homework => 'Homework Diary',
            self::Library => 'Library: Books, Issue & Return',
            self::FoodOrders => 'Food Orders: Tables, Billing, Riders & Cake Orders',
            self::Kitchen => 'Kitchen Display',
            self::Menu => 'Menu & Recipes',
            self::Production => 'Production',
            self::Catering => 'Catering: Events, Quotes & Bills',
            self::Projects => 'Projects: Work & Timesheets (no amounts)',
            self::Warehouse => 'Warehouse: Bins, Counts & Pick Lists',
            self::Quality => 'Quality: Inspections & Problems',
            self::Parcels => 'Parcels: Booking, Labels & Tracking',
            self::ParcelDispatch => 'Pickups, Riders & Run Sheets',
            self::ParcelHubs => 'Hubs & Bags: Between Branches',
            self::Franchises => 'Franchises: Terms & Their Account',
            self::CodCash => 'COD Deposits, Shipper Payouts & Invoices',
            self::ParcelSetup => 'Courier Setup: Cities, Rates & Settings',
            self::HealthDesk => 'Front Desk: Patients, OPD Tokens, Billing, Beds & Claims (no clinical records)',
            self::HealthClinical => 'Clinical Records: Visit Notes, Diagnoses, Prescriptions & Results',
        };
    }

    /** The same in the shop's own words (ShopTerm), as its menu says it: "Families", "Invoices: Edit / Cancel". */
    public function labelFor(?Shop $shop): string
    {
        if ($this === self::WhatsAppMessages && ! $this->repairsFor($shop)) {
            return 'Customer Messages (reminders)';
        }

        // A business that keeps no stock only opens its service menu with it.
        if ($this === self::Products && $shop !== null && ! $shop->showsModule(TypeModule::Stock)) {
            return ShopTerm::ServiceMenu->for($shop);
        }

        $term = ShopTerm::forScreen($this);

        return $term === null ? $this->label() : preg_replace('/^'.$term->default().'/', $term->for($shop), $this->label());
    }

    private function repairsFor(?Shop $shop): bool
    {
        return $shop === null || $shop->showsModule(TypeModule::Repairs) || $shop->usesTool(ServiceTradeTool::JobCards);
    }

    /** Whether a role in this shop has any use for it: not one its kind of business never opens, nor a module it has off. */
    public function usedBy(Shop $shop): bool
    {
        return match ($this) {
            // The Products permission also opens a service menu.
            self::Products => $shop->showsModule(TypeModule::Stock) || $shop->usesTool(ServiceTradeTool::ServiceMenu),
            self::ParcelHubs => $shop->usesTool(\App\Enums\CourierTool::Hubs) && ! $shop->isScreenHidden($this),
            self::Franchises => $shop->usesTool(\App\Enums\CourierTool::Franchises) && ! $shop->isScreenHidden($this),
            self::Projects => $shop->usesTool(CompanyTool::Projects) && ! $shop->isScreenHidden($this),
            self::Warehouse => $shop->usesTool(CompanyTool::Warehouse) && ! $shop->isScreenHidden($this),
            self::Quality => $shop->usesTool(CompanyTool::Quality) && ! $shop->isScreenHidden($this),
            default => ! $shop->isScreenHidden($this),
        };
    }

    public function routeName(): string
    {
        return match ($this) {
            self::Dashboard => 'dashboard',
            self::Products => 'products.index',
            self::StockAdjust => 'products.index',
            self::StockIns => 'stock-ins.index',
            self::Vendors => 'vendors.index',
            self::Customers => 'customers.index',
            self::Sales => 'sales.index',
            self::SalesEditCancel => 'sales.index',
            self::SalesViewCostPrice => 'sales.index',
            self::SalesReturns => 'sales.history',
            self::Promotions => 'promotions.index',
            self::SimSales => 'sim-sales.index',
            self::Udhaar => 'udhaar.index',
            self::BalanceLoads => 'balance-loads.index',
            self::WalletLoads => 'wallet-loads.index',
            self::ShopAccounts => 'settings.index',
            self::Bills => 'bills.index',
            self::BillsEditCancel => 'bills.index',
            self::Repairs => 'repairs.index',
            self::RepairsEditCancel => 'repairs.index',
            self::NadraVerifications => 'nadra-verifications.index',
            self::NadraVerificationsEditCancel => 'nadra-verifications.index',
            self::Expenses => 'expenses.index',
            self::ExpensesEditCancel => 'expenses.index',
            self::StockInsEditCancel => 'stock-ins.index',
            self::WalletLoadsEditCancel => 'wallet-loads.index',
            self::BalanceLoadsEditCancel => 'balance-loads.index',
            self::SimSalesEditCancel => 'sim-sales.index',
            self::Settings => 'settings.index',
            self::Reports => 'reports.index',
            self::Users => 'users.index',
            self::PartyLedger => 'party-ledger.index',
            self::CashBalances => 'cash-balances.index',
            self::SettingsCategories => 'settings.index',
            self::SettingsNetworks => 'settings.index',
            self::SettingsBillConfig => 'settings.index',
            self::SettingsPercentage => 'settings.index',
            self::SettingsBrands => 'settings.index',
            self::SettingsBranding => 'settings.index',
            self::Services => 'services.index',
            self::ServicesEditCancel => 'services.index',
            self::SettingsServices => 'settings.index',
            self::WhatsAppOrders => 'whatsapp-orders.index',
            self::WhatsAppOrdersDecide => 'whatsapp-orders.index',
            self::SettingsIntegrations => 'settings.index',
            self::WhatsAppMessages => 'whatsapp-messages.index',
            self::Marketing => 'marketing.posts',
            self::MarketingAnalytics => 'marketing.index',
            self::MarketingAds => 'marketing.ads',
            self::Branches => 'branches.index',
            self::StockTransfers => 'stock-transfers.index',
            self::PurchaseOrders => 'purchase-orders.index',
            self::ReceiveGoods => 'purchase-orders.index',
            self::VendorInvoices => 'purchase-orders.invoices',
            self::VendorInvoicesApprove => 'purchase-orders.invoices',
            self::Payroll => 'payroll.employees',
            self::PayrollRun => 'payroll.run',
            self::LedgerReports => 'ledger.trial-balance',
            self::OnlineOrders => 'online-orders.index',
            self::OnlineOrdersDecide => 'online-orders.index',
            self::Buybacks => 'buybacks.index',
            self::BuybacksCancel => 'buybacks.index',
            self::Students => 'students.index',
            self::StudentAttendance => 'student-attendance.index',
            self::FeeVouchers => 'fee-vouchers.index',
            self::FeeSetup => 'fee-setup.index',
            self::Exams => 'exams.index',
            self::Timetable => 'timetable.index',
            self::Transport => 'transport.index',
            self::Batches => 'batches.index',
            self::Homework => 'homework.index',
            self::Library => 'library.index',
            self::FoodOrders => 'food-orders.index',
            self::Kitchen => 'kitchen.index',
            self::Menu => 'menu.index',
            self::Production => 'production.index',
            self::Catering => 'catering.index',
            self::Projects => 'projects.index',
            self::Warehouse => 'warehouse.index',
            self::Quality => 'quality.index',
            self::Parcels => 'parcels.index',
            self::ParcelDispatch => 'run-sheets.index',
            self::ParcelHubs => 'parcel-hubs.index',
            self::Franchises => 'franchises.index',
            self::CodCash => 'cod.index',
            self::ParcelSetup => 'courier-setup.index',
            self::HealthDesk => 'patients.index',
            self::HealthClinical => 'opd.index',
        };
    }

    /**
     * Screens grouped into logical sections for the shop's own Role "Screen
     * Access" checklist, where every permission is granted on its own. The
     * Super Admin switches whole modules instead (ShopModule); a new screen
     * must be added there too.
     *
     * Given a shop, only the screens it uses (usedBy) are listed, and no
     * group only another kind of business has (Education). Without one, all.
     *
     * @return array<string, array<self>>
     */
    public static function grouped(?Shop $shop = null): array
    {
        $groups = [
            'Core' => [self::Dashboard, self::Products, self::StockAdjust, self::Customers, self::Reports, self::PartyLedger],
            'Inventory & Sales' => [self::StockIns, self::StockInsEditCancel, self::Buybacks, self::BuybacksCancel, self::PurchaseOrders, self::ReceiveGoods, self::VendorInvoices, self::VendorInvoicesApprove, self::Vendors, self::Sales, self::SalesEditCancel, self::SalesReturns, self::SalesViewCostPrice, self::Promotions, self::SimSales, self::SimSalesEditCancel],
            'Financial Services' => [self::BalanceLoads, self::BalanceLoadsEditCancel, self::WalletLoads, self::WalletLoadsEditCancel, self::Bills, self::BillsEditCancel, self::Repairs, self::RepairsEditCancel, self::NadraVerifications, self::NadraVerificationsEditCancel, self::Udhaar, self::Expenses, self::ExpensesEditCancel, self::Services, self::ServicesEditCancel],
            'Online Selling' => [self::WhatsAppOrders, self::WhatsAppOrdersDecide, self::OnlineOrders, self::OnlineOrdersDecide, self::WhatsAppMessages, self::Marketing, self::MarketingAnalytics, self::MarketingAds],
            'Administration' => [self::Users, self::ShopAccounts, self::CashBalances, self::Branches, self::StockTransfers, self::Payroll, self::PayrollRun, self::LedgerReports],
            'Settings' => [self::Settings, self::SettingsCategories, self::SettingsNetworks, self::SettingsBillConfig, self::SettingsPercentage, self::SettingsBrands, self::SettingsBranding, self::SettingsServices, self::SettingsIntegrations],
            'School' => [self::Students, self::StudentAttendance, self::FeeVouchers, self::FeeSetup, self::Exams, self::Timetable, self::Transport, self::Batches, self::Homework, self::Library],
            'Food' => [self::FoodOrders, self::Kitchen, self::Menu, self::Production, self::Catering],
            'Courier' => [self::Parcels, self::ParcelDispatch, self::ParcelHubs, self::CodCash, self::Franchises, self::ParcelSetup],
            'Health' => [self::HealthDesk, self::HealthClinical],
            // Each only for the companies whose tools have it (usedBy).
            'Company' => [self::Projects, self::Warehouse, self::Quality],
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
        if ($shop !== null && $shop->usesTool(\App\Enums\CompanyTool::Manufacturing)) {
            $groups['Company'] = [self::Production];
        }

        if ($shop !== null) {
            $groups = array_filter(array_map(fn (array $screens) => array_values(array_filter($screens, fn (self $screen) => $screen->usedBy($shop))), $groups));
        }

        return $groups;
    }
}
