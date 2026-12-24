<?php

namespace App\Models;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Enums\PlanType;
use App\Enums\Province;
use App\Enums\RetailTool;
use App\Enums\ScaleBarcodeKind;
use App\Enums\ShopModule;
use App\Enums\ShopScreen;
use App\Enums\ShopStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TaxAuthority;
use App\Enums\TypeModule;
use App\Enums\WholesaleTool;
use App\Ledger\LedgerGate;
use App\Support\BranchContext;
use App\Support\StoreEvents;
use App\Support\TypeProfile;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Shop extends Model
{
    protected $attributes = [
        'subscription_status' => 'inactive',
        'service_reminders_enabled' => true,
        'online_booking_enabled' => false,
        'admission_form_enabled' => false,
        // Education group: automatic parent alerts, the usual due day and the late fine.
        'school_alerts_enabled' => true,
        'health_alerts_enabled' => true,
        'fee_due_day' => 10,
        'fee_late_fine' => 0,
        'fee_share_basis' => 'after_concessions',
        'fee_share_scope' => 'batches',
        'friday_timetable' => false,
        'id_card_show_phone' => false,
        'id_card_show_address' => false,
        // Food group: seats customers, and takes tips, until the shop says otherwise.
        'food_dine_in' => true,
        'food_tips_enabled' => true,
        // Food group P2: catering deposits kept within 7 days of the event; reservations
        // without a deposit, 90 minutes, a 15-minute hold; QR orders wait for staff.
        'catering_forfeit_days' => 7,
        'reservation_deposits' => false,
        'reservation_minutes' => 90,
        'reservation_hold_minutes' => 15,
        'qr_orders_need_approval' => true,
        // The shop's own sales tax (App\Support\SalesTax): off until switched on.
        'sales_tax_enabled' => false,
        'sales_tax_inclusive' => false,
        // Retail: selling without an open shift is allowed, and loyalty is off, until the owner says otherwise.
        'cash_shifts_required' => false,
        'loyalty_enabled' => false,
        'loyalty_min_redeem' => 0,
        // A weighing scale's labels: off (no prefix) until the owner sets one.
        'scale_barcode_kind' => 'weight',
    ];

    protected $fillable = [
        'name',
        'phone',
        'email',
        'address',
        'plan_type',
        'plan_id',
        'subscription_status',
        'subscription_start_date',
        'auto_billing',
        'trial_ends_at',
        'products_allowed',
        'sales_allowed',
        'limit_overrides',
        'custom_plan_price',
        'feature_overrides',
        'disabled_screens',
        'hidden_screens',
        'enabled_modules',
        'business_category',
        'business_addons',
        'service_reminders_enabled',
        'online_booking_enabled',
        'booking_settings',
        'admission_form_enabled',
        'library_settings',
        'school_alerts_enabled',
        'health_alerts_enabled',
        'owner_clinical_access',
        'er_fee',
        'blood_fees',
        'fee_due_day',
        'fee_late_fine',
        'fee_share_basis',
        'fee_share_scope',
        'fee_bank_name',
        'fee_bank_account_title',
        'fee_bank_account_no',
        'fee_challan_prefix',
        'gpa_bands',
        'friday_timetable',
        'student_late_after',
        'id_card_show_phone',
        'id_card_show_address',
        'food_dine_in',
        'sales_tax_enabled',
        'sales_tax_authority',
        'sales_tax_rate',
        'sales_tax_card_rate',
        'sales_tax_inclusive',
        'ntn',
        'strn',
        'province',
        'fiscal_authority',
        'food_service_charge_percent',
        'food_service_charge_types',
        'food_tips_enabled',
        'catering_forfeit_days',
        'reservation_deposits',
        'reservation_minutes',
        'reservation_hold_minutes',
        'qr_orders_need_approval',
        'import_enabled',
        'barcode_enabled',
        'branding_enabled',
        'invoice_display_name',
        'invoice_address',
        'logo_path',
        'services_enabled',
        'variants_enabled',
        'measured_units_enabled',
        'expiry_tracking_enabled',
        'purchase_orders_enabled',
        'return_window_days',
        'cash_refunds_allowed',
        'store_credit_expiry_days',
        'cash_shifts_required',
        'loyalty_enabled',
        'loyalty_rupees_per_point',
        'loyalty_point_value',
        'loyalty_min_redeem',
        'loyalty_expiry_days',
        'scale_barcode_prefix',
        'scale_barcode_kind',
        'payroll_enabled',
        'payroll_tax_enabled',
        'eobi_enabled',
        'eobi_wage_base',
        'eobi_employee_percent',
        'eobi_employer_percent',
        'social_security_enabled',
        'social_security_percent',
        'social_security_ceiling',
        'online_store_enabled',
        'couriers_enabled',
        'result_alerts_enabled',
        'payroll_notice_dismissed_at',
        'ledger_enabled',
        // Round B: each branch sells only its own stock (App\Support\BranchStock). Off by default.
        'branch_stock_enabled',
        // A gym or trainer's own switch for enquiries (BusinessCategory::optionalSharedTools). Off by default.
        'enquiries_enabled',
        // A local courier's own switches for its shippers' login and API (BusinessCategory::optionalCourierTools). Off by default.
        'shipper_portal_enabled',
        'shipper_api_enabled',
        'whatsapp_ordering_enabled',
        'whatsapp_messaging_enabled',
        'social_enabled',
        'whatsapp_messages',
        'ads_enabled',
        'sim_sale_commission_percent',
        'balance_load_commission_percent',
        'wallet_load_commission_percent',
        'bills_commission_percent',
        'nadra_verification_commission_percent',
    ];

    protected function casts(): array
    {
        return [
            'plan_type' => PlanType::class,
            'province' => Province::class,
            'fiscal_authority' => TaxAuthority::class,
            'subscription_status' => SubscriptionStatus::class,
            'subscription_start_date' => 'date',
            'auto_billing' => 'boolean',
            'trial_ends_at' => 'datetime',
            'deactivated_at' => 'datetime',
            'closed_at' => 'datetime',
            'disabled_screens' => 'array',
            'hidden_screens' => 'array',
            'enabled_modules' => 'array',
            'business_category' => BusinessCategory::class,
            'business_addons' => 'array',
            'service_reminders_enabled' => 'boolean',
            'online_booking_enabled' => 'boolean',
            'booking_settings' => 'array',
            'admission_form_enabled' => 'boolean',
            'library_settings' => 'array',
            'school_alerts_enabled' => 'boolean',
            'health_alerts_enabled' => 'boolean',
            'owner_clinical_access' => 'boolean',
            'er_fee' => 'decimal:2',
            'blood_fees' => 'array',
            'fee_due_day' => 'integer',
            'fee_late_fine' => 'decimal:2',
            'gpa_bands' => 'array',
            'fee_share_basis' => \App\Enums\FeeShareBasis::class,
            'fee_share_scope' => \App\Enums\FeeShareScope::class,
            'friday_timetable' => 'boolean',
            'id_card_show_phone' => 'boolean',
            'id_card_show_address' => 'boolean',
            'import_enabled' => 'boolean',
            'barcode_enabled' => 'boolean',
            'branding_enabled' => 'boolean',
            'services_enabled' => 'boolean',
            'variants_enabled' => 'boolean',
            'measured_units_enabled' => 'boolean',
            'expiry_tracking_enabled' => 'boolean',
            'purchase_orders_enabled' => 'boolean',
            'return_window_days' => 'integer',
            'cash_refunds_allowed' => 'boolean',
            'store_credit_expiry_days' => 'integer',
            'cash_shifts_required' => 'boolean',
            'loyalty_enabled' => 'boolean',
            'loyalty_rupees_per_point' => 'decimal:2',
            'loyalty_point_value' => 'decimal:2',
            'loyalty_min_redeem' => 'integer',
            'loyalty_expiry_days' => 'integer',
            'scale_barcode_prefix' => 'integer',
            'scale_barcode_kind' => ScaleBarcodeKind::class,
            'payroll_enabled' => 'boolean',
            'payroll_tax_enabled' => 'boolean',
            'eobi_enabled' => 'boolean',
            'eobi_wage_base' => 'decimal:2',
            'eobi_employee_percent' => 'decimal:2',
            'eobi_employer_percent' => 'decimal:2',
            'social_security_enabled' => 'boolean',
            'social_security_percent' => 'decimal:2',
            'social_security_ceiling' => 'decimal:2',
            'online_store_enabled' => 'boolean',
            'couriers_enabled' => 'boolean',
            'result_alerts_enabled' => 'boolean',
            'food_dine_in' => 'boolean',
            'sales_tax_enabled' => 'boolean',
            'sales_tax_rate' => 'decimal:2',
            'sales_tax_card_rate' => 'decimal:2',
            'sales_tax_inclusive' => 'boolean',
            'food_service_charge_percent' => 'decimal:2',
            'food_service_charge_types' => 'array',
            'food_tips_enabled' => 'boolean',
            'catering_forfeit_days' => 'integer',
            'reservation_deposits' => 'boolean',
            'reservation_minutes' => 'integer',
            'reservation_hold_minutes' => 'integer',
            'qr_orders_need_approval' => 'boolean',
            'payroll_notice_dismissed_at' => 'datetime',
            'ledger_enabled' => 'boolean',
            'branch_stock_enabled' => 'boolean',
            'enquiries_enabled' => 'boolean',
            'shipper_portal_enabled' => 'boolean',
            'shipper_api_enabled' => 'boolean',
            'ledger_started_at' => 'datetime',
            'ledger_ready_at' => 'datetime',
            'ledger_frozen_at' => 'datetime',
            'ledger_epoch' => 'integer',
            'stock_tracked_from' => 'date',
            'whatsapp_ordering_enabled' => 'boolean',
            'whatsapp_messaging_enabled' => 'boolean',
            'social_enabled' => 'boolean',
            'whatsapp_messages' => 'array',
            'ads_enabled' => 'boolean',
            'limit_overrides' => 'array',
            'custom_plan_price' => 'decimal:2',
            'feature_overrides' => 'array',
            'sim_sale_commission_percent' => 'decimal:2',
            'balance_load_commission_percent' => 'decimal:2',
            'wallet_load_commission_percent' => 'decimal:2',
            'bills_commission_percent' => 'decimal:2',
            'nadra_verification_commission_percent' => 'decimal:2',
        ];
    }

    /**
     * Every shop has a Main branch from the moment it exists, so nothing
     * recorded for it is ever left without a branch.
     */
    protected static function booted(): void
    {
        // Switching the ledger off freezes it. Switching back on doesn't resume: that needs a new setup.
        static::saving(function (Shop $shop) {
            if ($shop->isDirty('ledger_enabled') && ! $shop->ledger_enabled && $shop->ledger_started_at !== null && $shop->ledger_frozen_at === null) {
                $shop->ledger_frozen_at = now();
            }
        });

        static::saved(fn (Shop $shop) => app(LedgerGate::class)->forget($shop->id));

        // Whatever switched it (a plan, an add-on lapsing, an admin), the store is told.
        static::updated(function (Shop $shop) {
            // Closing or reopening the shop pauses or resumes every connection (StoreConnection::featureOn).
            if ($shop->wasChanged('closed_at')) {
                StoreEvents::featureSwitched($shop, closing: true);
            } elseif ($shop->wasChanged('online_store_enabled')) {
                StoreEvents::featureSwitched($shop);
            }
        });

        static::creating(function (Shop $shop) {
            $shop->stock_tracked_from ??= \App\Support\BatchExpiry::today();
        });

        static::created(function (Shop $shop) {
            Branch::withoutGlobalScopes()->create(['shop_id' => $shop->id, 'name' => 'Main', 'is_main' => true]);
        });
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class)->where('is_owner', true);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function udhaarTransactions(): HasMany
    {
        return $this->hasMany(UdhaarTransaction::class);
    }

    public function stockIns(): HasMany
    {
        return $this->hasMany(StockIn::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function mainBranch(): HasOne
    {
        return $this->hasOne(Branch::class)->where('is_main', true);
    }

    public function hasMultipleBranches(): bool
    {
        return BranchContext::current()->hasMultipleBranches($this->id);
    }

    public function subscriptionInvoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * What this shop pays for one period of its plan: the price agreed with
     * it (custom_plan_price, set on the admin shop page) when there is one,
     * otherwise the plan's listed price. Null with no plan.
     */
    public function planPrice(): ?float
    {
        if ($this->custom_plan_price !== null) {
            return round((float) $this->custom_plan_price, 2);
        }

        return $this->plan ? round((float) $this->plan->price, 2) : null;
    }

    public function addons(): HasMany
    {
        return $this->hasMany(ShopAddon::class);
    }

    /**
     * Super Admin's platform-level override: a screen disabled here is
     * unreachable for every user of this shop, owner included, regardless
     * of their own role permissions. Checked first by User::hasAccessTo().
     */
    /**
     * Off for this shop by the Super Admin. A screen follows its module's
     * main screen (ShopModule), so an entry for a sub-permission alone,
     * saved before modules had one switch, no longer counts.
     */
    public function isScreenDisabled(ShopScreen|string $screen): bool
    {
        $value = $screen instanceof ShopScreen ? $screen->value : $screen;
        $module = ShopModule::forScreen($value);

        // A Retail counter module its plan leaves out (PlanCatalogue::RETAIL_MODULES) is off like an admin switch.
        if ($module !== null && in_array($module, \App\Support\PlanCatalogue::RETAIL_MODULES, true)
            && ! $this->planAllowsRow(\App\Support\PlanCatalogue::moduleKey($module))) {
            return true;
        }

        return in_array($module?->value ?? $value, $this->disabled_screens ?? [], true);
    }

    /**
     * Whether its plan lets it use a plan row (PlanCatalogue): HisabOKitab's
     * override for this shop (shops.feature_overrides) first, else the plan's
     * tick. A shop with no plan, a plan with no group (tests only) or a plan
     * that doesn't mention the row (saved before it existed, or sold to
     * another kind of business) leaves it on.
     */
    /**
     * The columns usesTool() reads, for a query that loads many shops just
     * to ask it (the reminder and alert jobs): its trade, related trades,
     * opted-in tools, plan and HisabOKitab's overrides.
     */
    /** What usesTool() reads, for a query that loads only these: closed_at too, since a closed shop uses no tool. */
    public const TOOL_COLUMNS = ['id', 'business_category', 'business_addons', 'enquiries_enabled', 'shipper_portal_enabled', 'shipper_api_enabled', 'plan_id', 'feature_overrides', 'closed_at'];

    public function planAllowsRow(string $key): bool
    {
        if (array_key_exists($key, $overrides = $this->feature_overrides ?? [])) {
            return (bool) $overrides[$key];
        }

        $plan = $this->plan_id === null ? null : $this->plan;

        if ($plan === null || $plan->business_group === null) {
            return true;
        }

        $row = \App\Support\PlanCatalogue::row($plan->business_group, $key);

        return $row === null || $plan->includesRow($row);
    }

    /**
     * A Wholesale / Distribution business (wholesaler, trader, distributor):
     * trade prices, credit control, aging. The one check for "is this a
     * wholesale shop"; the per-trade tools on top are usesTool().
     */
    public function isWholesale(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Wholesale;
    }

    /**
     * An online seller (social, Daraz, own brand): no counter, orders arrive
     * by message or from a store and leave by courier. The one check for "is
     * this an online shop"; the per-trade tools on top are usesTool().
     */
    public function isOnline(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Online;
    }

    /**
     * A service business (repair workshop, salon, spa, gym, personal training),
     * in either of its two groups. The one check for "is this a service
     * business"; the per-trade tools on top are usesTool().
     */
    public function isServiceTrade(): bool
    {
        return in_array($this->business_category?->group(), [\App\Enums\BusinessGroup::SalonFitness, \App\Enums\BusinessGroup::RepairCentres], true);
    }

    /**
     * A school, college or academy / tuition centre. The one check for "is
     * this an education business"; the per-sub-type tools on top are usesTool().
     */
    public function isEducation(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Education;
    }

    /**
     * A restaurant, home kitchen or bakery. The one check for "is this a food
     * business"; the per-sub-type tools on top are usesTool().
     */
    public function isFood(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Food;
    }

    /**
     * A manufacturer, importer / trading house or agency. The one check for
     * "is this a company"; the per-sub-type tools on top are usesTool().
     */
    public function isCompany(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Company;
    }

    /**
     * A courier company. The one check for "is this a courier"; the
     * per-sub-type tools on top are usesTool().
     */
    public function isCourier(): bool
    {
        return $this->business_category?->group() === \App\Enums\BusinessGroup::Courier;
    }

    /**
     * A clinic or hospital. The one check for "is this a health business";
     * the per-sub-type tools on top are usesTool().
     */
    public function isHealth(): bool
    {
        return $this->business_category?->group() === BusinessGroup::Health;
    }

    /**
     * Whether the owner opens clinical records without a clinical role. A
     * clinic's owner is nearly always its doctor, so yes unless switched off;
     * a hospital's owner is management, and as in any hospital the records
     * are need-to-know, so no unless switched on (Health Setup, logged).
     */
    public function ownerSeesClinical(): bool
    {
        return $this->owner_clinical_access ?? $this->business_category === BusinessCategory::Clinic;
    }

    /**
     * Whether it bills other businesses, so its customer form keeps their
     * business name and NTN / STRN and its invoice names who it is billed to:
     * a wholesale business, a company or a courier (its shippers are businesses).
     */
    public function billsBusinesses(): bool
    {
        return $this->isWholesale() || $this->isCompany() || $this->isCourier();
    }

    /**
     * Whether it seats customers at tables: a restaurant with dine-in on (a
     * burger counter, juice corner or stall switches it off on Food Setup).
     */
    public function servesDineIn(): bool
    {
        return $this->usesTool(\App\Enums\FoodTool::Tables) && (bool) $this->food_dine_in;
    }

    /**
     * The related trades this shop also runs (a salon that is also a spa).
     * Anything stored that its own trade can't combine with is ignored.
     *
     * @return list<BusinessCategory>
     */
    public function businessAddons(): array
    {
        if ($this->business_category === null || empty($this->business_addons)) {
            return [];
        }

        return array_map(fn (string $value) => BusinessCategory::from($value), $this->business_category->cleanAddons($this->business_addons));
    }

    /**
     * One of the tools its trade uses: Wholesale P2 (BusinessCategory::wholesaleTools),
     * Online P1 (onlineTools), the Services group (serviceTradeTools) or the
     * Education group (educationTools), the Food group (foodTools), the
     * Company group (companyTools) or the Courier group (courierTools); all but Online and Courier merged with any related
     * trade it also runs (a factory that also imports trades like a trader).
     * Only those trades have any. And only while its plan includes the tool
     * (planAllowsRow): the one place every tool screen, action and job asks.
     */
    public function usesTool(
        WholesaleTool|RetailTool|\App\Enums\OnlineTool|\App\Enums\ServiceTradeTool|\App\Enums\EducationTool
            |\App\Enums\FoodTool|\App\Enums\CompanyTool|\App\Enums\CourierTool|\App\Enums\SharedTool|\App\Enums\HealthTool $tool,
    ): bool
    {
        // Its trade uses it, and its plan sells it (owner, 2026-12-18): every tool is a row its group's plans tick.
        // A closed shop uses none, so nothing a tool does runs for it: scheduled work, public pages, devices.
        return ! $this->isClosed() && $this->tradeUsesTool($tool) && $this->planAllowsRow(\App\Support\PlanCatalogue::toolKey($tool));
    }

    /** Whether its trade (and any related trade it runs) has the tool, whatever its plan says. */
    public function tradeUsesTool(
        WholesaleTool|RetailTool|\App\Enums\OnlineTool|\App\Enums\ServiceTradeTool|\App\Enums\EducationTool
            |\App\Enums\FoodTool|\App\Enums\CompanyTool|\App\Enums\CourierTool|\App\Enums\SharedTool|\App\Enums\HealthTool $tool,
    ): bool
    {
        $tools = match (true) {
            // Cross-group tools: always on for some sub-types, or switched on by the shop where its sub-type allows it.
            $tool instanceof \App\Enums\SharedTool => array_merge(
                $this->business_category?->sharedTools() ?? [],
                $this->optedInSharedTools(),
                ...array_map(fn (BusinessCategory $c) => $c->sharedTools(), $this->businessAddons()),
            ),
            // A shop from before business categories was a mobile shop (sellsDevices), so it has a retail shop's purchase returns.
            $tool instanceof WholesaleTool => array_merge(($this->business_category ?? BusinessCategory::MobileElectronics)->wholesaleTools(), ...array_map(fn (BusinessCategory $c) => $c->wholesaleTools(), $this->businessAddons())),
            // A shop from before business categories was a mobile shop: a retail shop.
            $tool instanceof RetailTool => ($this->business_category ?? BusinessCategory::MobileElectronics)->retailTools(),
            $tool instanceof \App\Enums\CompanyTool => array_merge($this->business_category?->companyTools() ?? [], ...array_map(fn (BusinessCategory $c) => $c->companyTools(), $this->businessAddons())),
            $tool instanceof \App\Enums\CourierTool => array_merge(
                $this->business_category?->courierTools() ?? [],
                array_filter($this->business_category?->optionalCourierTools() ?? [], fn (\App\Enums\CourierTool $t) => (bool) $this->{$t->switchColumn()}),
            ),
            $tool instanceof \App\Enums\OnlineTool => $this->business_category?->onlineTools() ?? [],
            $tool instanceof \App\Enums\EducationTool => array_merge($this->business_category?->educationTools() ?? [], ...array_map(fn (BusinessCategory $c) => $c->educationTools(), $this->businessAddons())),
            $tool instanceof \App\Enums\HealthTool => $this->business_category?->healthTools() ?? [],
            $tool instanceof \App\Enums\FoodTool => array_merge($this->business_category?->foodTools() ?? [], ...array_map(fn (BusinessCategory $c) => $c->foodTools(), $this->businessAddons())),
            default => array_merge($this->business_category?->serviceTradeTools() ?? [], ...array_map(fn (BusinessCategory $c) => $c->serviceTradeTools(), $this->businessAddons())),
        };

        return in_array($tool, $tools, true);
    }

    /**
     * The cross-group tools this shop may switch on for itself (its sub-type's
     * or a related trade's optionalSharedTools()), whether or not it has.
     *
     * @return list<\App\Enums\SharedTool>
     */
    public function optionalSharedTools(): array
    {
        $tools = array_merge(
            $this->business_category?->optionalSharedTools() ?? [],
            ...array_map(fn (BusinessCategory $c) => $c->optionalSharedTools(), $this->businessAddons()),
        );

        return array_values(array_column(array_map(fn (\App\Enums\SharedTool $t) => ['k' => $t->value, 't' => $t], $tools), 't', 'k'));
    }

    /** @return list<\App\Enums\SharedTool> the optional tools the shop has switched on */
    protected function optedInSharedTools(): array
    {
        return array_values(array_filter(
            $this->optionalSharedTools(),
            fn (\App\Enums\SharedTool $tool) => match ($tool) {
                \App\Enums\SharedTool::Enquiries => (bool) $this->enquiries_enabled,
                // Never optional: on for its sub-types only (BusinessCategory::sharedTools).
                \App\Enums\SharedTool::PurchaseSuggestions => false,
            },
        ));
    }

    /**
     * Whether the shop connects its own courier account (CourierKey): to send its own
     * parcels (the plan's Courier booking) or, as a courier, to hand some on (ParcelForwards).
     */
    public function connectsCouriers(): bool
    {
        return (bool) $this->couriers_enabled || $this->usesTool(\App\Enums\CourierTool::Forwarding);
    }

    /**
     * Whether the shop keeps a list of parcels: booked through a connected courier
     * (the plan's Courier booking) or typed in by an online seller who books on the
     * courier's own portal (OnlineTool::Delivery).
     */
    public function tracksParcels(): bool
    {
        return (bool) $this->couriers_enabled || $this->usesTool(\App\Enums\OnlineTool::Delivery);
    }

    /** The kind of business its category belongs to (pricing redesign); null for a shop with no category. */
    public function businessGroup(): ?BusinessGroup
    {
        return $this->business_category?->group();
    }

    /**
     * False when it's on a plan sold to another kind of business (pricing
     * redesign D7): its category was changed after it got the plan. Nothing
     * changes by itself; the admin move tool lists it.
     */
    public function planFitsBusiness(): bool
    {
        return $this->plan?->business_group === null || $this->plan->business_group === $this->businessGroup();
    }

    /**
     * Whether a feature means anything for this kind of business: a plan
     * feature outside its group (BusinessGroup::planFeatures) doesn't, say
     * result alerts for a restaurant. Features no plan controls, and every
     * feature for a shop with no category, always do.
     */
    public function groupUses(FeatureKey $feature): bool
    {
        $group = $this->businessGroup();

        return $group === null || ! $feature->planControlled() || in_array($feature, $group->planFeatures(), true);
    }

    /** A weighing scale's labels can be read at the register: it scans barcodes and sells by weight. */
    public function canReadScaleLabels(): bool
    {
        return (bool) $this->barcode_enabled && (bool) $this->measured_units_enabled;
    }

    /**
     * Whether the Super Admin's switches list this feature for the shop: its
     * group uses it (groupUses), or it is on anyway, so it can be turned off.
     */
    public function listsFeature(FeatureKey $feature): bool
    {
        return $this->groupUses($feature) || (bool) $this->{$feature->column()};
    }

    /**
     * Warranty tracking and instalment sales: for phone and electronics shops,
     * and for shops from before business categories (which were mobile shops).
     */
    public function sellsDevices(): bool
    {
        return $this->business_category === null || $this->business_category === BusinessCategory::MobileElectronics;
    }

    /** A counter module (SIM sales, repairs...) the shop has in its menu. */
    public function showsCounterModule(ShopModule $module): bool
    {
        return ! $this->isScreenHidden($module->mainScreen());
    }

    /**
     * Whether products, stock, purchasing and returns mean anything for this
     * shop. Schools, salons, spas, gyms, trainers and agencies sell services
     * and switch it on themselves (TypeProfile); one that has products, stock
     * or suppliers recorded keeps it.
     */
    public function keepsStock(): bool
    {
        return $this->showsModule(TypeModule::Stock);
    }

    /**
     * Not in this shop's menu: its kind of business doesn't use it
     * (TypeProfile), or the owner hid it in Settings › Modules.
     */
    public function isScreenHidden(ShopScreen|string $screen): bool
    {
        $value = $screen instanceof ShopScreen ? $screen->value : $screen;

        if (in_array($value, $this->hidden_screens ?? [], true)) {
            return true;
        }

        // Commission percentages are for the counter services: gone with the last of them.
        if ($value === ShopScreen::SettingsPercentage->value) {
            return ! collect(TypeModule::COMMISSION)->contains(fn (TypeModule $module) => $this->showsModule($module));
        }

        $module = TypeModule::forScreen($value);

        return $module !== null && ! $this->showsModule($module);
    }

    /**
     * How its kind of business has a module: 'has' (always), 'on' (until
     * hidden), 'optional' (once switched on) or null (not offered). A related
     * trade it also runs counts, whichever gives the most.
     */
    public function moduleMode(TypeModule $module): ?string
    {
        $modes = array_map(
            fn (TypeProfile $profile) => $profile->mode($module),
            [TypeProfile::forShop($this), ...array_map(fn (BusinessCategory $c) => TypeProfile::for($c), $this->businessAddons())],
        );

        return collect(['has', 'on', 'optional'])->first(fn (string $mode) => in_array($mode, $modes, true));
    }

    /**
     * Whether the shop uses this part of the app. What its type says, its
     * owner's own switch, and whether there is anything in it already: records
     * are never put out of reach by a type, only by the owner.
     */
    public function showsModule(TypeModule $module): bool
    {
        $mode = $this->moduleMode($module);

        // Never switched off, even by a choice left from when it was another kind of business.
        if ($mode === 'has') {
            return true;
        }

        if (array_intersect($module->hiddenKeys(), $this->hidden_screens ?? []) !== []) {
            return false;
        }

        if ($mode === 'on') {
            return true;
        }

        if ($mode === 'optional' && in_array($module->value, $this->enabled_modules ?? [], true)) {
            return true;
        }

        $with = TypeProfile::forShop($this)->with[$module->value] ?? null;

        return ($mode === null && $with !== null && $this->showsModule($with)) || $module->hasRecords($this);
    }

    /** Whether it can have the module at all, switched on or not: what HisabOKitab's own switches for the shop list. */
    public function offersModule(TypeModule $module): bool
    {
        return $this->moduleMode($module) !== null
            || isset(TypeProfile::forShop($this)->with[$module->value])
            || $module->hasRecords($this);
    }

    /**
     * What Settings › Modules lists: the modules its type lets it switch, and
     * any other that already has records in it, so the owner can still hide it.
     *
     * @return list<TypeModule>
     */
    public function switchableModules(): array
    {
        return array_values(array_filter(
            [TypeModule::Stock, TypeModule::Sales, TypeModule::BalanceLoads, TypeModule::WalletLoads, TypeModule::SimSales, TypeModule::Bills, TypeModule::Nadra, TypeModule::Repairs],
            fn (TypeModule $module) => match ($this->moduleMode($module)) {
                'has' => false,
                'on', 'optional' => true,
                default => $module->hasRecords($this),
            },
        ));
    }

    /** The owner's switch in Settings › Modules. */
    public function setModule(TypeModule $module, bool $on): void
    {
        $enabled = array_values(array_diff($this->enabled_modules ?? [], [$module->value]));
        $hidden = array_values(array_diff($this->hidden_screens ?? [], $module->hiddenKeys()));

        if ($on && $this->moduleMode($module) === 'optional') {
            $enabled[] = $module->value;
        }

        // An optional module with nothing in it is off once it isn't on; anything else has to be hidden.
        if (! $on && ($this->moduleMode($module) !== 'optional' || $module->hasRecords($this))) {
            $hidden = [...$hidden, ...$module->hiddenKeys()];
        }

        $this->update(['enabled_modules' => $enabled ?: null, 'hidden_screens' => $hidden ?: null]);
    }

    /**
     * The day after the paid period's last day. No overflow, so it matches
     * SubscriptionInvoice::periodEndFor(): a period from 31 Jan renews on
     * 28 Feb, not 3 Mar.
     */
    public function expectedRenewalDate(): ?Carbon
    {
        if (! $this->subscription_start_date || ! $this->plan_type) {
            return null;
        }

        return match ($this->plan_type) {
            PlanType::Monthly => $this->subscription_start_date->copy()->addMonthNoOverflow(),
            PlanType::Yearly => $this->subscription_start_date->copy()->addYearNoOverflow(),
        };
    }

    public function isSubscriptionActive(): bool
    {
        return $this->subscription_status === SubscriptionStatus::Active;
    }

    /** Its account status, set by HisabOKitab (App\Actions\ShopLifecycle): closed wins over inactive. */
    public function status(): ShopStatus
    {
        return match (true) {
            $this->closed_at !== null => ShopStatus::Closed,
            $this->deactivated_at !== null => ShopStatus::Inactive,
            default => ShopStatus::Active,
        };
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /** Nobody at the shop may sign in: it is inactive or closed. */
    public function blocksSignIn(): bool
    {
        return $this->status() !== ShopStatus::Active;
    }

    /** Shops not closed: what scheduled work and public pages run for. */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNotNull('closed_at');
    }

    /** Not found, for a public page or link of a closed shop (or of no shop). */
    public static function abortIfClosed(?int $shopId): void
    {
        abort_if($shopId === null || self::whereKey($shopId)->closed()->exists(), 404);
    }

    /**
     * Either half of WhatsApp is on. For what both halves need: the number's
     * connection, the bot's welcome texts, inbound webhooks and marketing.
     */
    public function usesWhatsApp(): bool
    {
        return $this->whatsapp_ordering_enabled || $this->whatsapp_messaging_enabled;
    }

    /**
     * Branding-aware on purpose: a shop with branding_enabled off must show
     * its plain name even if invoice_display_name is still sitting in the
     * column from a previous opt-in — zero behavior change while off.
     */
    public function invoiceDisplayName(): string
    {
        if ($this->branding_enabled && $this->invoice_display_name) {
            return $this->invoice_display_name;
        }

        return $this->name;
    }

    public function invoiceAddress(): ?string
    {
        if ($this->branding_enabled && $this->invoice_address) {
            return $this->invoice_address;
        }

        return null;
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    /**
     * DomPDF can't fetch our own /storage URLs back over HTTP, so the logo
     * is embedded as a base64 data URI, matching the pattern already used
     * for HisabOKitab's own logo in SubscriptionInvoicePdfService.
     */
    public function logoDataUri(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($this->logo_path)) {
            return null;
        }

        $mime = $disk->mimeType($this->logo_path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) $disk->get($this->logo_path));
    }

    /**
     * The shop's own wording for a customisable WhatsApp message in one
     * language, or null to use the standard text.
     */
    public function whatsappMessage(string $key, string $language): ?string
    {
        $text = ($this->whatsapp_messages ?? [])[$key][$language] ?? null;

        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
