<?php

namespace App\Enums;

use App\Support\TypeProfile;

/**
 * The specific kind of business, chosen at signup under a BusinessGroup.
 *
 * The old catch-all OnlineSeller is kept for shops that already have it, but
 * signup no longer offers it: see BusinessGroup::signupCases(). Bakery came
 * back with the Food group (2026-11-28) under its old value, so shops that
 * already had it are bakeries in that group now.
 */
enum BusinessCategory: string
{
    // Shops (Retail)
    case MobileElectronics = 'mobile_electronics';
    case Kiryana = 'kiryana';
    case Pharmacy = 'pharmacy';
    case Clothing = 'clothing';
    case Other = 'other';

    // Wholesale / Distribution
    case Wholesaler = 'wholesaler';
    case Trader = 'trader';
    case Distributor = 'distributor';

    // Online sellers
    case SocialSeller = 'social_seller';
    case DarazSeller = 'daraz_seller';
    case OnlineBrand = 'online_brand';

    // Services & appointments
    case RepairWorkshop = 'repair_workshop';
    case Salon = 'salon';
    case Spa = 'spa';
    case Gym = 'gym';
    case PersonalTraining = 'personal_training';

    // Schools & academies
    case School = 'school';
    case College = 'college';
    case Academy = 'academy';

    // Food group (2026-11-28). Fast food is a cuisine, not a type: a burger counter,
    // a juice corner or a stall is a restaurant without dine-in, or a home kitchen.
    case Restaurant = 'restaurant';
    case HomeKitchen = 'home_kitchen';
    case Bakery = 'bakery';
    // Food group P2: events quoted per head and billed on the final headcount.
    case Catering = 'catering';

    // Companies & agencies (2026-12-05). A chain is not a type: it is any type with branches.
    case Manufacturer = 'manufacturer';
    // An importer or trading house buys in bulk and sells on to businesses; distinct from
    // Wholesale's Trader, which it starts out trading like (import tools come in P2).
    case TradingCompany = 'trading_company';
    // An ad, design or software agency: sells time and deliverables, keeps no stock.
    case Agency = 'agency';

    // Courier & Logistics (2026-12-21). One city or a few, with its own riders.
    case LocalCourier = 'local_courier';
    // Branches or franchises in many cities: hubs, bags, franchise shares, a shipper portal and a booking API on top.
    case CourierNetwork = 'courier_network';

    // Hospitals & Clinics. A clinic is one doctor or a few in OPD; a hospital adds departments, wards and admissions.
    case Clinic = 'clinic';
    case Hospital = 'hospital';

    // Not offered at signup any more
    case OnlineSeller = 'online_seller';

    public function label(): string
    {
        return match ($this) {
            self::MobileElectronics => 'Mobile & electronics shop',
            self::Kiryana => 'Kiryana / general store',
            self::Pharmacy => 'Pharmacy / medical store',
            self::Clothing => 'Clothing & shoes',
            self::Other => 'Other shop',
            self::Wholesaler => 'Wholesaler',
            self::Trader => 'Trader',
            self::Distributor => 'Distributor',
            self::SocialSeller => 'Facebook / Instagram / WhatsApp seller',
            self::DarazSeller => 'Daraz seller',
            self::OnlineBrand => 'Small online brand',
            self::RepairWorkshop => 'Repair workshop (AC, bike, auto, appliances)',
            self::Salon => 'Salon / barber',
            self::Spa => 'Spa / aesthetic & skin clinic',
            self::Gym => 'Gym / fitness club',
            self::PersonalTraining => 'Personal training / fitness studio',
            self::School => 'School',
            self::College => 'College',
            self::Academy => 'Academy / tuition centre',
            self::Restaurant => 'Restaurant, café or fast food',
            self::HomeKitchen => 'Home kitchen (orders & delivery)',
            self::Bakery => 'Bakery & sweets',
            self::Catering => 'Catering & events',
            self::Manufacturer => 'Manufacturer / factory',
            self::TradingCompany => 'Importer / trading house',
            self::Agency => 'Agency / software house',
            self::LocalCourier => 'Local Courier',
            self::CourierNetwork => 'Courier Network',
            self::Clinic => 'Clinic (doctors and OPD)',
            self::Hospital => 'Hospital (OPD, wards and admissions)',
            self::OnlineSeller => 'Online seller (Daraz / social media)',
        };
    }

    public function group(): ?BusinessGroup
    {
        return BusinessGroup::of($this);
    }

    /**
     * Whether this trade keeps stock, so stock, purchase and returns reports
     * apply to it. Schools, colleges, academies, salons, spas, gyms,
     * trainers and agencies sell services and switch stock on themselves
     * if they sell items too (TypeProfile, Shop::keepsStock()).
     */
    public function keepsStock(): bool
    {
        return in_array(TypeModule::Stock, TypeProfile::for($this)->has, true);
    }

    /**
     * Grocers and pharmacies sell goods that expire, so they start with expiry
     * tracking on (soonest-expiry sells first, expired stock can't be sold).
     * Only ever switched on by the defaults, never off.
     */
    public function tracksExpiryByDefault(): bool
    {
        // Food businesses too: their ingredients and baked goods expire.
        return in_array($this, [self::Kiryana, self::Pharmacy, self::Restaurant, self::HomeKitchen, self::Bakery, self::Catering], true);
    }

    /** What the second, lower price is called in this trade (PriceTiers). */
    public function tradePriceLabel(): string
    {
        return match ($this) {
            self::Distributor => 'Trade price',
            self::Trader => 'Wholesale rate',
            default => 'Wholesale price',
        };
    }

    /**
     * The Wholesale P2 tools each trade uses (WholesaleTool), in one place so
     * widening one is a one-line change. Retail gets purchase returns only;
     * every other trade gets none.
     *
     * @return list<WholesaleTool>
     */
    public function wholesaleTools(): array
    {
        return match ($this) {
            // Goods to other cities go by transporter (adda), against a bilty.
            self::Wholesaler => [WholesaleTool::Cheques, WholesaleTool::PurchaseReturns, WholesaleTool::BonusQuantity, WholesaleTool::Bilty],
            self::Trader => [WholesaleTool::Cheques, WholesaleTool::PurchaseReturns, WholesaleTool::BonusQuantity, WholesaleTool::Contra, WholesaleTool::Bilty],
            self::Distributor => [WholesaleTool::Cheques, WholesaleTool::PurchaseReturns, WholesaleTool::BonusQuantity, WholesaleTool::SalesOrders, WholesaleTool::Routes, WholesaleTool::Schemes],
            // A factory sells to dealers on credit, against orders it makes up and delivers.
            self::Manufacturer => [WholesaleTool::Cheques, WholesaleTool::PurchaseReturns, WholesaleTool::BonusQuantity, WholesaleTool::SalesOrders],
            // An importer trades like a trader until its import tools come (P2).
            self::TradingCompany => self::Trader->wholesaleTools(),
            // Every retail shop sends expired, damaged or wrong stock back to its vendor too.
            self::MobileElectronics, self::Kiryana, self::Pharmacy, self::Clothing, self::Other => [WholesaleTool::PurchaseReturns],
            default => [],
        };
    }

    /**
     * The Retail group's own tools (RetailTool): every retail sub-type has
     * shifts and loyalty, clothing also alterations and layaway. A shop
     * decides whether to use them (loyalty is off until the owner sets its
     * rates). Every other trade gets none.
     *
     * @return list<RetailTool>
     */
    public function retailTools(): array
    {
        return match ($this) {
            self::MobileElectronics, self::Kiryana, self::Pharmacy, self::Other => [RetailTool::CashShifts, RetailTool::Loyalty],
            // Tailoring alterations and lay-by are how clothing is sold; widen here if another trade asks.
            self::Clothing => [RetailTool::CashShifts, RetailTool::Loyalty, RetailTool::Alterations, RetailTool::Layaway],
            default => [],
        };
    }

    /**
     * The Online P1 tools each online trade uses (OnlineTool), in one place so
     * widening one (say, delivery charges for a kiryana) is a one-line change.
     * Every other trade gets none.
     *
     * @return list<OnlineTool>
     */
    public function onlineTools(): array
    {
        return match ($this) {
            self::SocialSeller, self::DarazSeller, self::OnlineBrand => OnlineTool::cases(),
            // Asking us to build a website is for every business but a school (owner, 2026-11-30).
            default => $this->group() === BusinessGroup::Education ? [] : [OnlineTool::WebsiteRequests],
        };
    }

    /**
     * The Services group's tools each trade uses (ServiceTradeTool), in one place.
     * A shop that also runs a related trade (business_addons) gets both lists:
     * Shop::usesTool() merges them. Every other trade gets none.
     *
     * @return list<ServiceTradeTool>
     */
    public function serviceTradeTools(): array
    {
        $beauty = [ServiceTradeTool::ServiceMenu, ServiceTradeTool::Appointments, ServiceTradeTool::WalkIns, ServiceTradeTool::StaffEarnings,
            ServiceTradeTool::Memberships, ServiceTradeTool::GiftVouchers, ServiceTradeTool::Deposits, ServiceTradeTool::ClientNotes, ServiceTradeTool::Broadcasts,
            ServiceTradeTool::StaffAttendance, ServiceTradeTool::OnlineBooking, ServiceTradeTool::AutoRenewal];
        $fitness = [ServiceTradeTool::ServiceMenu, ServiceTradeTool::Appointments, ServiceTradeTool::StaffEarnings, ServiceTradeTool::Memberships, ServiceTradeTool::CheckIns,
            ServiceTradeTool::ClientNotes, ServiceTradeTool::Broadcasts, ServiceTradeTool::StaffAttendance, ServiceTradeTool::OnlineBooking, ServiceTradeTool::AutoRenewal,
            ServiceTradeTool::Progress];

        return match ($this) {
            self::RepairWorkshop => [ServiceTradeTool::JobCards, ServiceTradeTool::ServiceMenu, ServiceTradeTool::Deposits, ServiceTradeTool::StaffEarnings,
                ServiceTradeTool::ClientNotes, ServiceTradeTool::StaffAttendance, ServiceTradeTool::Contracts],
            self::Salon, self::Spa => $beauty,
            self::Gym => [...$fitness, ServiceTradeTool::Biometric],
            self::PersonalTraining => $fitness,
            // Schools reuse staff attendance as it is (teachers clock in) and the fingerprint device
            // (teachers, and students with a guardian's consent, on the shop's one PIN range), nothing else.
            self::School, self::College, self::Academy => [ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric],
            // Kitchens reuse staff attendance (waiters, cooks and riders clock in) and the fingerprint device as they are.
            self::Restaurant, self::HomeKitchen, self::Bakery, self::Catering => [ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric],
            // A factory floor or warehouse clocks in, by PIN or on the fingerprint device.
            self::Manufacturer, self::TradingCompany => [ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric],
            // A clinic bills procedures and lab tests from its service menu, pays doctors their share and
            // lets patients book online; a hospital also takes the advance at admission.
            self::Clinic => [ServiceTradeTool::ServiceMenu, ServiceTradeTool::StaffEarnings, ServiceTradeTool::StaffAttendance, ServiceTradeTool::Biometric, ServiceTradeTool::OnlineBooking],
            self::Hospital => [...self::Clinic->serviceTradeTools(), ServiceTradeTool::Deposits],
            // An agency sells from a service menu, takes advances and keeps client notes.
            self::Agency => [ServiceTradeTool::ServiceMenu, ServiceTradeTool::Deposits, ServiceTradeTool::ClientNotes, ServiceTradeTool::StaffAttendance],
            default => [],
        };
    }

    /**
     * The Education group's tools each sub-type uses (EducationTool), in one
     * place. Schools and colleges get the timetable and transport; academies
     * get batches instead (a batch carries its own days and time). A school
     * that also runs an academy (business_addons) gets both lists. Every
     * other trade gets none.
     *
     * @return list<EducationTool>
     */
    public function educationTools(): array
    {
        $shared = [EducationTool::Students, EducationTool::Fees, EducationTool::StudentAttendance, EducationTool::Exams, EducationTool::Homework, EducationTool::Library];

        return match ($this) {
            self::School => [...$shared, EducationTool::Timetable, EducationTool::Transport],
            self::College => [...$shared, EducationTool::Timetable, EducationTool::Transport, EducationTool::Semesters],
            self::Academy => [...$shared, EducationTool::Batches],
            default => [],
        };
    }

    /**
     * The Food group's tools each sub-type uses (FoodTool), in one place. A
     * home kitchen is a restaurant without the floor; a bakery sells from
     * stock it makes (production) and takes cake orders, and has no kitchen
     * tickets of its own. A restaurant with a bakery counter (business_addons)
     * gets both lists. Every other trade gets none.
     *
     * @return list<FoodTool>
     */
    public function foodTools(): array
    {
        $kitchen = [FoodTool::Orders, FoodTool::Menu, FoodTool::Kitchen, FoodTool::Riders];

        // P2: a restaurant takes reservations and table QR orders; delivery platforms send
        // orders to any kitchen that delivers; a caterer quotes events per head.
        return match ($this) {
            self::Restaurant => [...$kitchen, FoodTool::Tables, FoodTool::Reservations, FoodTool::QrOrdering, FoodTool::Platforms],
            self::HomeKitchen => [...$kitchen, FoodTool::Platforms, FoodTool::MealPlans],
            self::Bakery => [FoodTool::Orders, FoodTool::Menu, FoodTool::Riders, FoodTool::Production, FoodTool::CakeOrders, FoodTool::Platforms, FoodTool::MealPlans],
            self::Catering => [FoodTool::Orders, FoodTool::Menu, FoodTool::Catering],
            default => [],
        };
    }

    /**
     * The Company group's tools each sub-type uses (CompanyTool), in one
     * place. Every company quotes and records tax its clients withhold; a
     * manufacturer also produces from a bill of materials; an agency bills
     * projects by milestone and retainers by month. A manufacturer that also
     * imports (business_addons) gets both lists. Every other trade gets none.
     *
     * @return list<CompanyTool>
     */
    public function companyTools(): array
    {
        return match ($this) {
            self::Manufacturer => [CompanyTool::Manufacturing, CompanyTool::ProductionPlanning, CompanyTool::Warehouse, CompanyTool::Quality, CompanyTool::Capacity, CompanyTool::Maintenance, CompanyTool::Quotations, CompanyTool::ClientWithholding],
            self::TradingCompany => [CompanyTool::Quotations, CompanyTool::ClientWithholding, CompanyTool::Imports, CompanyTool::Warehouse, CompanyTool::Quality],
            self::Agency => [CompanyTool::Quotations, CompanyTool::Proposals, CompanyTool::Projects, CompanyTool::Tasks, CompanyTool::Deliverables, CompanyTool::ClientPortal, CompanyTool::Retainers, CompanyTool::ClientWithholding],
            default => [],
        };
    }

    /**
     * The Courier & Logistics group's tools (CourierTool), in one place. A
     * network runs everything a local courier does, with its own tools on
     * top (CourierTool::networkOnly()), and has the shipper login and API from
     * the start; a local courier switches those on (optionalCourierTools()).
     * Every other trade gets none.
     *
     * @return list<CourierTool>
     */
    public function courierTools(): array
    {
        return match ($this) {
            self::LocalCourier => array_values(array_filter(CourierTool::cases(), fn (CourierTool $tool) => ! in_array($tool, [...CourierTool::networkOnly(), ...$this->optionalCourierTools()], true))),
            self::CourierNetwork => CourierTool::cases(),
            default => [],
        };
    }

    /**
     * The Hospitals & Clinics group's tools (HealthTool), in one place. A
     * hospital runs everything a clinic does, with departments, wards,
     * admissions and the theatre on top (HealthTool::hospitalOnly()).
     * Every other trade gets none.
     *
     * @return list<HealthTool>
     */
    public function healthTools(): array
    {
        return match ($this) {
            self::Clinic => array_values(array_filter(HealthTool::cases(), fn (HealthTool $tool) => ! in_array($tool, HealthTool::hospitalOnly(), true))),
            self::Hospital => HealthTool::cases(),
            default => [],
        };
    }

    /**
     * The cross-group tools (SharedTool) each sub-type always has, in one
     * place. Enquiries are for businesses with a real "before they buy"
     * cycle (CRM investigation, 2026-12-07): a company quoting other
     * businesses, a school's admission season, a distributor winning new
     * shops on its beats. Not a wholesaler or trader: their dealers come to
     * them.
     *
     * Purchase suggestions are for trades that buy stock again and again from
     * regular suppliers: every wholesale trade (a wholesaler or trader
     * reorders its lines weekly just like a distributor, even without booked
     * orders), a bakery and a caterer (ingredients for production and
     * events) and a manufacturer (materials for work orders). Not an
     * importer, an agency, a restaurant or a retail shop, by the owner's
     * scope (2026-12-07).
     *
     * Staff leave is for every sub-type: each has staff.
     *
     * A shop that also runs a related trade (business_addons) gets both
     * lists.
     *
     * @return list<SharedTool>
     */
    public function sharedTools(): array
    {
        return [...$this->chosenSharedTools(), SharedTool::StaffLeave];
    }

    /** @return list<SharedTool> the shared tools only some sub-types have */
    protected function chosenSharedTools(): array
    {
        return match ($this) {
            self::Manufacturer => [SharedTool::Enquiries, SharedTool::PurchaseSuggestions],
            self::TradingCompany, self::Agency => [SharedTool::Enquiries],
            self::School, self::College, self::Academy => [SharedTool::Enquiries],
            self::Distributor => [SharedTool::Enquiries, SharedTool::PurchaseSuggestions],
            self::Wholesaler, self::Trader => [SharedTool::PurchaseSuggestions],
            self::Bakery, self::Catering => [SharedTool::PurchaseSuggestions],
            default => [],
        };
    }

    /**
     * What a local courier may switch on for itself (Settings › Modules, owner
     * only), off until it does (owner, 2026-12-21). Its plan still has to
     * include it. Never one already in courierTools().
     *
     * @return list<CourierTool>
     */
    public function optionalCourierTools(): array
    {
        return $this === self::LocalCourier ? [CourierTool::ShipperPortal, CourierTool::ShipperApi] : [];
    }

    /**
     * Cross-group tools a sub-type may switch on for itself (Settings ›
     * Modules, owner only), off until it does: a gym or trainer that follows
     * up membership enquiries. Never one already in sharedTools().
     *
     * @return list<SharedTool>
     */
    public function optionalSharedTools(): array
    {
        return match ($this) {
            self::Gym, self::PersonalTraining => [SharedTool::Enquiries],
            default => [],
        };
    }

    /**
     * Related trades one shop may also run (a salon that is also a spa, a gym
     * with personal training, a school with an evening academy, a restaurant
     * with a bakery counter). Only these pairs combine; nothing else does.
     *
     * @return list<self>
     */
    public function combinesWith(): array
    {
        return match ($this) {
            self::Salon => [self::Spa],
            self::Spa => [self::Salon],
            self::Gym => [self::PersonalTraining],
            self::PersonalTraining => [self::Gym],
            // A school with an evening academy in the same building.
            self::School => [self::Academy],
            self::Academy => [self::School],
            // A restaurant with a bakery and sweets counter.
            self::Restaurant => [self::Bakery, self::Catering],
            self::Bakery => [self::Restaurant],
            // A restaurant that also caters events.
            self::Catering => [self::Restaurant],
            // A factory that also imports and trades.
            self::Manufacturer => [self::TradingCompany],
            self::TradingCompany => [self::Manufacturer],
            default => [],
        };
    }

    /**
     * The values in $addons this trade may combine with, in order, once each.
     *
     * @return list<string>
     */
    public function cleanAddons(array $addons): array
    {
        $allowed = array_map(fn (self $c) => $c->value, $this->combinesWith());

        return array_values(array_unique(array_filter(array_map('strval', $addons), fn ($v) => in_array($v, $allowed, true))));
    }

    /** @return list<string> service categories a new service business starts with */
    public function starterServiceCategories(): array
    {
        return match ($this) {
            self::RepairWorkshop => ['Labour', 'Site visits'],
            self::Salon => ['Hair', 'Skin', 'Nails', 'Makeup'],
            self::Agency => ['Design', 'Development', 'Marketing'],
            self::Spa => ['Massage', 'Skin', 'Body'],
            self::Gym => ['Memberships', 'Personal training', 'Classes'],
            self::PersonalTraining => ['Personal training', 'Classes'],
            self::Clinic => ['Consultation', 'Procedures', 'Lab tests'],
            self::Hospital => ['Consultation', 'Procedures', 'Lab tests', 'Room charges', 'Packages'],
            default => [],
        };
    }

    /** Pharmacies, and clinics and hospitals for their dispensary, record each medicine's generic (salt) name and DRAP number. */
    public function usesMedicineFields(): bool
    {
        return in_array($this, [self::Pharmacy, self::Clinic, self::Hospital], true);
    }

    /** @return list<string> product categories a new shop starts with (TypeProfile) */
    public function starterCategories(): array
    {
        return TypeProfile::for($this)->categories;
    }
}
