<?php

namespace App\Support;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\CompanyTool;
use App\Enums\CourierTool;
use App\Enums\EducationTool;
use App\Enums\FeatureKey;
use App\Enums\FoodTool;
use App\Enums\HealthTool;
use App\Enums\LimitKey;
use App\Enums\OnlineTool;
use App\Enums\RetailTool;
use App\Enums\ServiceTradeTool;
use App\Enums\SharedTool;
use App\Enums\ShopModule;
use App\Enums\TypeModule;
use App\Enums\WholesaleTool;

/**
 * What a group's plans can sell, row by row (owner, 2026-12-18): its core
 * limits (BusinessGroup::coreLimits), its plan features
 * (BusinessGroup::planFeatures), every tool any of its sub-types uses, and
 * for Retail the counter modules a mobile shop runs. A row with no role in
 * a group isn't listed for it at all, not even struck through. Each plan
 * ticks rows and may give a countable one a limit; a blank limit is
 * unlimited. Every sub-type of the group sees every row, labelled with who
 * has it when only some do ("Tables (for restaurants)").
 *
 * Left out on purpose, free on every plan: returns, store credit, exchanges,
 * promotions and pack selling (no tool enum at all), Get a website
 * (OnlineTool::WebsiteRequests, every group but Education), and the per-shop
 * admin switches (variants, weighed items, expiry, ledger: not plan-controlled).
 *
 * A plan that doesn't mention a row (made before it existed, or sold to
 * another group) leaves it on: only an admin unticking it takes it away.
 */
final class PlanCatalogue
{
    /** Tools no plan controls: the same for every group that has them. */
    public const FREE_TOOLS = [OnlineTool::WebsiteRequests];

    /** The Retail counter modules sold as rows, in pricing order. */
    public const RETAIL_MODULES = [ShopModule::Repairs, ShopModule::SimSales, ShopModule::BalanceLoads, ShopModule::WalletLoads, ShopModule::Bills, ShopModule::NadraVerifications, ShopModule::Buybacks];

    /**
     * The rows a plan switches for its shops: tools, then modules, then
     * features. What shops, the admin shop page and limits go by; the core
     * limits have their own meters there.
     *
     * @return list<PlanRow>
     */
    public static function rowsFor(BusinessGroup $group): array
    {
        static $cache = [];

        return $cache[$group->value] ??= [...self::toolRows($group), ...self::moduleRows($group), ...self::featureRows($group)];
    }

    /** @return list<PlanRow> every row of $group's plans, in editor and pricing order: its core limits first, then rowsFor */
    public static function listFor(BusinessGroup $group): array
    {
        return [...self::coreRows($group), ...self::rowsFor($group)];
    }

    /** @return list<PlanRow> the core limits as rows, labelled with who keeps stock when only some sub-types do */
    public static function coreRows(BusinessGroup $group): array
    {
        return array_map(
            fn (LimitKey $key) => new PlanRow($key->value, $key->label(), $key, $key === LimitKey::Products ? self::stockAudience($group) : [], $key),
            $group->coreLimits(),
        );
    }

    /** @return list<BusinessCategory> the group's sub-types that keep stock, or none when all do */
    protected static function stockAudience(BusinessGroup $group): array
    {
        $stock = $group->stockTypes();

        return count($stock) === count($group->signupCases()) ? [] : $stock;
    }

    public static function row(BusinessGroup $group, string $key): ?PlanRow
    {
        foreach (self::rowsFor($group) as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function keysFor(BusinessGroup $group): array
    {
        return array_map(fn (PlanRow $row) => $row->key, self::rowsFor($group));
    }

    /** The row key a tool is stored under. */
    public static function toolKey(WholesaleTool|RetailTool|OnlineTool|ServiceTradeTool|EducationTool|FoodTool|CompanyTool|CourierTool|SharedTool|HealthTool $tool): string
    {
        return 'tool:'.$tool->value;
    }

    public static function moduleKey(ShopModule $module): string
    {
        return 'module:'.$module->value;
    }

    /** "restaurants", "gyms and personal trainers", "schools, colleges and academies" */
    public static function audienceLabel(array $categories): string
    {
        $names = array_map(fn (BusinessCategory $category) => self::plural($category), $categories);

        return 'for '.(count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : $names[0]);
    }

    /** @return list<PlanRow> */
    protected static function featureRows(BusinessGroup $group): array
    {
        // A limit this group never counts (a food business's online orders: BusinessGroup::uncountedLimits) gets no number.
        return array_map(
            fn (FeatureKey $feature) => new PlanRow(
                $feature->value,
                $feature->label(),
                $feature,
                in_array($feature, BusinessGroup::PRODUCT_FEATURES, true) ? self::stockAudience($group) : [],
                in_array($feature->limit(), $group->planLimits(), true) ? $feature->limit() : null,
            ),
            array_values(array_filter(FeatureKey::pricingOrder(), fn (FeatureKey $feature) => in_array($feature, $group->planFeatures(), true))),
        );
    }

    /** @return list<PlanRow> */
    protected static function toolRows(BusinessGroup $group): array
    {
        $types = $group->signupCases();
        $rows = [];

        foreach (self::toolOrder($group) as $tool) {
            if (in_array($tool, self::FREE_TOOLS, true)) {
                continue;
            }

            $have = array_values(array_filter($types, fn (BusinessCategory $type) => in_array($tool, self::toolsOf($type), true)));

            if ($have !== []) {
                $rows[] = new PlanRow(self::toolKey($tool), self::toolLabel($tool), $tool, count($have) === count($types) ? [] : $have);
            }
        }

        return $rows;
    }

    /** @return list<PlanRow> */
    protected static function moduleRows(BusinessGroup $group): array
    {
        if ($group !== BusinessGroup::Retail) {
            return [];
        }

        $types = $group->signupCases();

        // Labelled with the sub-types that can have each one (TypeProfile).
        return array_map(function (ShopModule $module) use ($types) {
            $have = array_values(array_filter($types, fn (BusinessCategory $type) => TypeProfile::for($type)->mode(TypeModule::forScreen($module->mainScreen())) !== null));

            return new PlanRow(self::moduleKey($module), self::moduleLabel($module), $module, count($have) === count($types) ? [] : $have);
        }, self::RETAIL_MODULES);
    }

    /** Every tool $type can have: always, or by switching it on (Shop::usesTool's lists). @return list<object> */
    protected static function toolsOf(BusinessCategory $type): array
    {
        return [
            ...$type->retailTools(), ...$type->wholesaleTools(), ...$type->onlineTools(), ...$type->serviceTradeTools(), ...$type->educationTools(),
            ...$type->foodTools(), ...$type->companyTools(), ...$type->courierTools(), ...$type->optionalCourierTools(), ...$type->sharedTools(), ...$type->optionalSharedTools(),
            ...$type->healthTools(),
        ];
    }

    /** The group's own kind of tool first, then the borrowed ones (staff attendance in a school), then shared ones. */
    protected static function toolOrder(BusinessGroup $group): array
    {
        $own = match ($group) {
            BusinessGroup::Retail => [...RetailTool::cases(), ...WholesaleTool::cases()],
            BusinessGroup::Wholesale => WholesaleTool::cases(),
            BusinessGroup::Online => OnlineTool::cases(),
            BusinessGroup::SalonFitness, BusinessGroup::RepairCentres => ServiceTradeTool::cases(),
            BusinessGroup::Education => EducationTool::cases(),
            BusinessGroup::Food => FoodTool::cases(),
            BusinessGroup::Company => CompanyTool::cases(),
            BusinessGroup::Courier => CourierTool::cases(),
            BusinessGroup::Health => HealthTool::cases(),
        };

        $order = [];

        foreach ([...$own, ...WholesaleTool::cases(), ...CompanyTool::cases(), ...ServiceTradeTool::cases(), ...OnlineTool::cases(), ...SharedTool::cases()] as $tool) {
            if (! in_array($tool, $order, true)) {
                $order[] = $tool;
            }
        }

        return $order;
    }

    public static function toolLabel(WholesaleTool|RetailTool|OnlineTool|ServiceTradeTool|EducationTool|FoodTool|CompanyTool|CourierTool|SharedTool|HealthTool $tool): string
    {
        return match ($tool) {
            RetailTool::CashShifts => 'Cashier shifts & cash drawer counts',
            RetailTool::Loyalty => 'Loyalty points',
            RetailTool::Alterations => 'Alterations with pickup dates',
            RetailTool::Layaway => 'Layaway: items held against a deposit',
            WholesaleTool::Cheques => 'Cheques & PDC register',
            WholesaleTool::PurchaseReturns => 'Purchase returns to suppliers',
            WholesaleTool::BonusQuantity => 'Bonus stock on purchases',
            WholesaleTool::Contra => 'Contra: a customer who is also a vendor',
            WholesaleTool::SalesOrders => 'Sales orders, load sheets & challans',
            WholesaleTool::Routes => 'Delivery routes & order bookers',
            WholesaleTool::Schemes => 'Trade schemes & claims',
            WholesaleTool::Bilty => 'Bilty & transporter on dispatches',
            OnlineTool::Delivery => 'Delivery details & charges',
            OnlineTool::OrderHolds => 'Stock held for pending orders',
            OnlineTool::CourierSettlements => 'Courier payouts',
            OnlineTool::ParcelReturns => 'RTO & parcel returns',
            OnlineTool::Marketplace => 'Daraz order & payout imports',
            OnlineTool::PaymentLinks => 'JazzCash payment links',
            OnlineTool::ReviewRequests => 'Review requests',
            OnlineTool::Storefronts => 'Shopify & WooCommerce stores',
            OnlineTool::WebsiteRequests => 'Get a website',
            OnlineTool::OrderConfirmations => 'Order confirmation by link or WhatsApp',
            ServiceTradeTool::JobCards => 'Job cards',
            ServiceTradeTool::ServiceMenu => 'Service menu',
            ServiceTradeTool::Appointments => 'Appointments',
            ServiceTradeTool::WalkIns => 'Walk-in queue',
            ServiceTradeTool::StaffEarnings => 'Staff commission',
            ServiceTradeTool::Memberships => 'Memberships & packages',
            ServiceTradeTool::GiftVouchers => 'Gift vouchers',
            ServiceTradeTool::Deposits => 'Advances & deposits',
            ServiceTradeTool::CheckIns => 'Member check-ins',
            ServiceTradeTool::Biometric => 'Fingerprint device check-in',
            ServiceTradeTool::ClientNotes => 'Client notes',
            ServiceTradeTool::Broadcasts => 'Broadcasts',
            ServiceTradeTool::StaffAttendance => 'Staff attendance',
            ServiceTradeTool::OnlineBooking => 'Online booking page & waitlist',
            ServiceTradeTool::AutoRenewal => 'Automatic membership renewal (Safepay)',
            ServiceTradeTool::Progress => 'Member progress: measurements & workout plans',
            ServiceTradeTool::Contracts => 'Maintenance contracts (AMC)',
            EducationTool::Students => 'Students & families',
            EducationTool::Fees => 'Fee vouchers & defaulters',
            EducationTool::StudentAttendance => 'Student attendance & absence alerts',
            EducationTool::Exams => 'Exams & report cards',
            EducationTool::Timetable => 'Timetable',
            EducationTool::Transport => 'Transport routes',
            EducationTool::Batches => 'Batches & teacher fee share',
            EducationTool::Homework => 'Homework diary for parents',
            EducationTool::Library => 'Library & late fines',
            EducationTool::Semesters => 'Semesters, GPA & transcripts',
            FoodTool::Orders => 'Food orders & bills',
            FoodTool::Tables => 'Tables & dine-in',
            FoodTool::Kitchen => 'Kitchen tickets & screen',
            FoodTool::Menu => 'Menu & recipes',
            FoodTool::Riders => 'Riders & delivery',
            FoodTool::Production => 'Production from recipes',
            FoodTool::CakeOrders => 'Cake orders',
            FoodTool::Catering => 'Catering events & per-head quotes',
            FoodTool::Reservations => 'Table reservations',
            FoodTool::QrOrdering => 'Table QR ordering',
            FoodTool::Platforms => 'Delivery platform orders',
            FoodTool::MealPlans => 'Tiffin plans & standing orders',
            CompanyTool::Manufacturing => 'Production, work orders & job work',
            CompanyTool::ProductionPlanning => 'Parts planning & production schedule',
            CompanyTool::Warehouse => 'Warehouse bins, stock counts & pick lists',
            CompanyTool::Quality => 'Quality inspections & problem log',
            CompanyTool::Capacity => 'Capacity scheduling: work centres & load',
            CompanyTool::Maintenance => 'Maintenance: schedules, breakdowns & spare parts',
            CompanyTool::Quotations => 'Quotations & proforma invoices',
            CompanyTool::Proposals => 'Proposals accepted online',
            CompanyTool::Deliverables => 'Project files and client approval',
            CompanyTool::ClientPortal => 'Client portal',
            CompanyTool::Projects => 'Projects billed by milestone',
            CompanyTool::Tasks => 'Task board for projects',
            CompanyTool::Retainers => 'Monthly retainers',
            CompanyTool::ClientWithholding => 'Tax withheld by clients',
            CompanyTool::Imports => 'Import shipments & landed cost',
            CourierTool::Parcels => 'Parcel booking, rate cards & labels',
            CourierTool::Pickups => 'Pickup requests',
            CourierTool::Riders => 'Riders, run sheets & proof of delivery',
            CourierTool::Cod => 'COD deposits & shipper payouts',
            CourierTool::ShipperInvoices => 'Monthly shipper invoices',
            CourierTool::Tracking => 'WhatsApp tracking & status updates',
            CourierTool::Forwarding => 'Forwarding to Leopards, PostEx, TCS, Trax & M&P',
            CourierTool::Hubs => 'Hubs, bags & branch cash',
            CourierTool::Franchises => 'Franchises & their share',
            CourierTool::ShipperPortal => 'Shipper portal logins',
            CourierTool::ShipperApi => 'Booking API for shippers',
            SharedTool::Enquiries => 'Enquiries & follow-ups',
            SharedTool::PurchaseSuggestions => 'Purchase suggestions',
            SharedTool::StaffLeave => 'Staff leave: requests, approvals & balances',
            HealthTool::Patients => 'Patient registration & MR numbers',
            HealthTool::Opd => 'Doctors\' appointments & OPD tokens',
            HealthTool::Consultations => 'Consultation notes & prescriptions',
            HealthTool::ResultsLink => 'Patient results link (one-time code)',
            HealthTool::LabOrders => 'Lab & radiology orders with results',
            HealthTool::Dispensary => 'In-house dispensary',
            HealthTool::PanelBilling => 'Panel & insurance claims',
            HealthTool::Departments => 'Departments & their revenue',
            HealthTool::Wards => 'Wards, rooms & bed board',
            HealthTool::Admissions => 'Admissions, running bill & discharge',
            HealthTool::Theatre => 'Operation theatre & procedure packages',
            HealthTool::InpatientCharts => 'Inpatient charts: medicine record (MAR), vitals, ICU chart, notes',
            HealthTool::Emergency => 'Emergency room register & MLC register',
            HealthTool::BirthsDeaths => 'Birth & death registers',
            HealthTool::BloodBank => 'Blood bank: donors, screening, stock, cross-match & issue',
            HealthTool::Cssd => 'Sterile supply (CSSD): sterilizer cycles & instrument sets',
        };
    }

    public static function moduleLabel(ShopModule $module): string
    {
        return match ($module) {
            ShopModule::Repairs => 'Repairs',
            ShopModule::SimSales => 'SIM sales',
            ShopModule::BalanceLoads => 'Balance loads',
            ShopModule::WalletLoads => 'Wallet loads',
            ShopModule::Bills => 'Utility bill payments',
            ShopModule::NadraVerifications => 'NADRA verification',
            ShopModule::Buybacks => 'Used phone buyback & trade-in',
            default => $module->label(),
        };
    }

    protected static function plural(BusinessCategory $category): string
    {
        return match ($category) {
            BusinessCategory::MobileElectronics => 'mobile shops',
            BusinessCategory::Kiryana => 'kiryana stores',
            BusinessCategory::Pharmacy => 'pharmacies',
            BusinessCategory::Clothing => 'clothing shops',
            BusinessCategory::Other => 'other shops',
            BusinessCategory::Wholesaler => 'wholesalers',
            BusinessCategory::Trader => 'traders',
            BusinessCategory::Distributor => 'distributors',
            BusinessCategory::SocialSeller => 'social sellers',
            BusinessCategory::DarazSeller => 'Daraz sellers',
            BusinessCategory::OnlineBrand => 'online brands',
            BusinessCategory::OnlineSeller => 'online sellers',
            BusinessCategory::RepairWorkshop => 'repair workshops',
            BusinessCategory::Salon => 'salons',
            BusinessCategory::Spa => 'spas',
            BusinessCategory::Gym => 'gyms',
            BusinessCategory::PersonalTraining => 'personal trainers',
            BusinessCategory::School => 'schools',
            BusinessCategory::College => 'colleges',
            BusinessCategory::Academy => 'academies',
            BusinessCategory::Restaurant => 'restaurants',
            BusinessCategory::HomeKitchen => 'home kitchens',
            BusinessCategory::Bakery => 'bakeries',
            BusinessCategory::Catering => 'caterers',
            BusinessCategory::Manufacturer => 'manufacturers',
            BusinessCategory::TradingCompany => 'importers',
            BusinessCategory::Agency => 'agencies',
            BusinessCategory::LocalCourier => 'local couriers',
            BusinessCategory::CourierNetwork => 'courier networks',
            BusinessCategory::Clinic => 'clinics',
            BusinessCategory::Hospital => 'hospitals',
        };
    }
}
