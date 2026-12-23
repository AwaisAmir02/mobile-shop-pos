<?php

namespace App\Support;

use App\Enums\BusinessCategory as Type;
use App\Enums\ShopTerm as Term;
use App\Enums\TypeModule as Module;
use App\Models\Shop;

/**
 * What one kind of business sees, in one place: the parts of the app it has,
 * the ones it can switch on or off itself, the product categories it starts
 * with and the words it uses. The menu, the access checks, Settings › Modules
 * and Roles, the reports, the dashboard and the plans all read this, each time
 * a page opens, so a shop whose type changes is right straight away.
 *
 * What a trade's own tools are (job cards, fee vouchers, the kitchen) is in
 * BusinessCategory's tool lists; this is about the screens every shop used to
 * get because the app began as a mobile shop's.
 *
 * - $has: always there, no switch.
 * - $on: there until the owner hides it.
 * - $optional: not there until the owner switches it on.
 * - $with: there whenever another module is ('promotions' => Stock).
 * - Anything else isn't offered to the type at all.
 *
 * A module with records in it is always shown unless the owner hid it
 * (Shop::showsModule). A new type has to be added to the match in for(), and
 * TypeProfileTest pins every type's exact set.
 */
final readonly class TypeProfile
{
    /**
     * @param  list<Module>  $has
     * @param  list<Module>  $on
     * @param  list<Module>  $optional
     * @param  array<string, Module>  $with
     * @param  list<string>  $categories
     * @param  array<string, string>  $terms
     */
    private function __construct(
        public array $has,
        public array $on = [],
        public array $optional = [],
        public array $with = [],
        public array $categories = [],
        public array $terms = [],
    ) {}

    /** A shop from before business types was a mobile shop. */
    public static function forShop(?Shop $shop): self
    {
        return self::for($shop?->business_category ?? Type::MobileElectronics);
    }

    public static function for(Type $type): self
    {
        static $made = [];

        return $made[$type->value] ??= self::make($type);
    }

    private static function make(Type $type): self
    {
        $shop = [Module::Sales, Module::Stock, Module::Promotions];
        $counter = [Module::BalanceLoads, Module::WalletLoads, Module::Bills];

        return match ($type) {
            // ── Retail ──
            Type::MobileElectronics => new self(
                has: [...$shop, Module::Brands, Module::Buybacks],
                on: [Module::BalanceLoads, Module::WalletLoads, Module::SimSales, Module::Bills, Module::Nadra, Module::Repairs],
                // Its two built-in categories, Mobile Phone and Accessory, are MainCategory::ensureDefaultsExist().
            ),
            Type::Kiryana => new self(has: $shop, optional: $counter, categories: ['Grocery', 'Household']),
            Type::Pharmacy => new self(has: $shop, categories: ['Medicines', 'Personal care'], terms: [Term::Products->value => 'Medicines & Products']),
            Type::Clothing => new self(has: $shop, categories: ['Men', 'Women', 'Kids']),
            Type::Other => new self(has: $shop, optional: $counter, categories: ['General']),

            // ── Wholesale ──
            Type::Wholesaler, Type::Trader => new self(has: $shop, categories: ['General'], terms: self::wholesaleTerms()),
            Type::Distributor => new self(has: $shop, categories: ['General'], terms: [
                ...self::wholesaleTerms(), Term::Customers->value => 'Shops & Dealers', Term::Customer->value => 'Shop / Dealer',
            ]),

            // ── Online ──
            Type::SocialSeller, Type::DarazSeller, Type::OnlineBrand, Type::OnlineSeller => new self(
                has: $shop, categories: ['General'], terms: [Term::Udhaar->value => 'Payments Due'],
            ),

            // ── Salon, spa and gym ──
            Type::Salon, Type::Spa => new self(
                has: [Module::Sales, Module::Promotions], optional: [Module::Stock], categories: ['Retail products'],
                terms: [...self::clients(), Term::Sales->value => 'Billing', Term::Udhaar->value => 'Balance Due'],
            ),
            Type::Gym, Type::PersonalTraining => new self(
                has: [Module::Sales, Module::Promotions], optional: [Module::Stock], categories: ['Supplements', 'Accessories'],
                terms: [
                    Term::Customers->value => 'Members & Clients', Term::Customer->value => 'Client',
                    Term::Appointments->value => 'Sessions', Term::Udhaar->value => 'Fees Due',
                ],
            ),

            // ── Repair ──
            Type::RepairWorkshop => new self(has: $shop, categories: ['Spare parts'], terms: [
                Term::Products->value => 'Parts', Term::Sales->value => 'Billing',
            ]),

            // ── Education ──
            Type::School => self::education('School'),
            Type::College => self::education('College'),
            Type::Academy => self::education('Academy'),

            // ── Food ──
            Type::Restaurant, Type::HomeKitchen => new self(
                has: [Module::Stock], optional: [Module::Sales], with: [Module::Promotions->value => Module::Sales],
                categories: ['Ingredients', 'Drinks'], terms: self::foodTerms('Ingredients & Stock'),
            ),
            Type::Bakery => new self(has: $shop, categories: ['Bakery', 'Sweets'], terms: self::foodTerms('Items & Ingredients')),
            Type::Catering => new self(
                has: [Module::Stock], optional: [Module::Sales], with: [Module::Promotions->value => Module::Sales],
                categories: ['Ingredients', 'Drinks'], terms: [...self::foodTerms('Ingredients & Stock'), ...self::clients()],
            ),

            // ── Company ──
            Type::Manufacturer => new self(
                has: [Module::Sales, Module::Stock], categories: ['Raw material', 'Packing', 'Finished goods'], terms: self::companyTerms(),
            ),
            Type::TradingCompany => new self(has: [Module::Sales, Module::Stock], categories: ['General'], terms: self::companyTerms()),
            Type::Agency => new self(
                has: [Module::Sales], optional: [Module::Stock], with: [Module::Promotions->value => Module::Stock],
                terms: [...self::clients(), Term::Sales->value => 'Invoices', Term::Udhaar->value => 'Receivables', Term::ServiceMenu->value => 'Services'],
            ),

            // ── Hospitals & Clinics ──
            // Its bills come from visits and admissions; the register stays for counter sales. Stock is the
            // dispensary's, switched on when the dispensary starts (HealthSetup::startDispensary).
            Type::Clinic, Type::Hospital => new self(
                has: [Module::Sales], optional: [Module::Stock], with: [Module::Promotions->value => Module::Stock],
                categories: ['Medicines', 'Consumables'],
                terms: [Term::Customers->value => 'Payer Accounts', Term::Customer->value => 'Payer', Term::Udhaar->value => 'Dues', Term::Sales->value => 'Bills'],
            ),

            // ── Courier & Logistics ──
            // No till: its bills come from parcels (walk-in receipts, payouts, monthly invoices). One that also
            // sells flyers and boxes switches stock on, and the register comes with it.
            Type::LocalCourier, Type::CourierNetwork => new self(
                has: [], optional: [Module::Stock], with: [Module::Sales->value => Module::Stock, Module::Promotions->value => Module::Stock],
                categories: ['Packing material'],
                terms: [Term::Customers->value => 'Shippers', Term::Customer->value => 'Shipper', Term::Udhaar->value => 'Receivables', Term::Sales->value => 'Counter Sales'],
            ),
        };
    }

    private static function education(string $section): self
    {
        return new self(
            has: [Module::Sales], optional: [Module::Stock], with: [Module::Promotions->value => Module::Stock],
            categories: ['Books', 'Uniforms', 'Stationery'],
            terms: [
                Term::Customers->value => 'Families', Term::Customer->value => 'Family', Term::Udhaar->value => 'Fee Dues',
                Term::Sales->value => 'Bookshop Sales', Term::SchoolSection->value => $section, Term::EnquiriesHint->value => 'Asked, not admitted yet',
            ],
        );
    }

    /** @return array<string, string> */
    private static function wholesaleTerms(): array
    {
        return [Term::Udhaar->value => 'Receivables', ...self::suppliers()];
    }

    /** @return array<string, string> */
    private static function foodTerms(string $products): array
    {
        return [Term::Udhaar->value => 'Balance Due', Term::Products->value => $products, ...self::suppliers()];
    }

    /** @return array<string, string> */
    private static function companyTerms(): array
    {
        return [Term::Udhaar->value => 'Receivables', Term::Products->value => 'Materials & Goods', Term::Sales->value => 'Invoices'];
    }

    /** @return array<string, string> */
    private static function suppliers(): array
    {
        return [Term::Vendors->value => 'Suppliers', Term::Vendor->value => 'Supplier'];
    }

    /** @return array<string, string> */
    private static function clients(): array
    {
        return [Term::Customers->value => 'Clients', Term::Customer->value => 'Client'];
    }

    /** 'has', 'on', 'optional', or null when the type isn't offered it. */
    public function mode(Module $module): ?string
    {
        return match (true) {
            in_array($module, $this->has, true) => 'has',
            in_array($module, $this->on, true) => 'on',
            in_array($module, $this->optional, true) => 'optional',
            default => null,
        };
    }
}
