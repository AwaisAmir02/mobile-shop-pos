<?php

namespace App\Enums;

/**
 * Step 1 of the signup business picker. Only groups with real feature support
 * are listed; Clinic/Lab is left out until built.
 * Service businesses are two groups (owner, 2026-12-18): salons, spas, gyms
 * and trainers, and repair workshops, so each owner finds their own at
 * signup. Neither is called "services": that name is the mobile shop's
 * Services module, feature and route.
 * Nothing is stored on the shop for the group: it keeps only its
 * BusinessCategory. A plan stores the group it is sold to (plans.business_group).
 */
enum BusinessGroup: string
{
    case Retail = 'retail';
    case Wholesale = 'wholesale';
    case Online = 'online';
    case SalonFitness = 'salon_fitness';
    case RepairCentres = 'repair_centres';
    case Education = 'education';
    case Food = 'food';
    case Company = 'company';

    public function label(): string
    {
        return match ($this) {
            self::Retail => 'Shops (Retail)',
            self::Wholesale => 'Wholesale / Distribution',
            self::Online => 'Online seller',
            self::SalonFitness => 'Salon, Gym & Personal Training',
            self::RepairCentres => 'Repair & Service Centres',
            self::Education => 'Schools & academies',
            self::Food => 'Food & restaurants',
            self::Company => 'Companies & Agencies',
        };
    }

    /** The label inside a sentence: "Plans for salon, gym & personal training". */
    public function inSentence(): string
    {
        return mb_strtolower($this->label());
    }

    public function description(): string
    {
        return match ($this) {
            self::Retail => 'You sell to customers at a counter.',
            self::Wholesale => 'You sell in bulk to shops and other businesses.',
            self::Online => 'You sell through social media, Daraz or your own site.',
            self::SalonFitness => 'A salon, barber, spa, gym or trainer: appointments, memberships and staff commission.',
            self::RepairCentres => 'A repair workshop for ACs, bikes, cars or appliances: job cards, parts and warranty.',
            self::Education => 'A school, college, academy or tuition centre: students, monthly fees and attendance.',
            self::Food => 'A restaurant, café, fast food counter, home kitchen, bakery or caterer: menu, kitchen tickets, delivery and events.',
            self::Company => 'A factory, importer or agency: production, quotations, sales tax invoices and client billing.',
        };
    }

    /** The group's part of its pricing page URL (/pricing/salon-gym) and of signup links (?group=salon-gym). */
    public function slug(): string
    {
        return match ($this) {
            self::SalonFitness => 'salon-gym',
            self::RepairCentres => 'repair',
            default => $this->value,
        };
    }

    public static function fromSlug(?string $slug): ?self
    {
        return collect(self::cases())->first(fn (self $group) => $group->slug() === $slug);
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_map(fn (self $group) => $group->slug(), self::cases());
    }

    /**
     * The plan features a plan sold to this group can include (owner, 2026-12-02).
     * A group plan stores only these (Plan::saving), so a feature outside the
     * list is never switched by the plan: a shop moved onto it keeps its own
     * switch for that feature.
     *
     * @return list<FeatureKey> in FeatureKey::planCases() order
     */
    public function planFeatures(): array
    {
        $own = match ($this) {
            self::Retail => [FeatureKey::Barcode, FeatureKey::PurchaseOrders, FeatureKey::WhatsAppOrdering, FeatureKey::OnlineStore, FeatureKey::Couriers, FeatureKey::Services],
            self::Wholesale => [FeatureKey::Barcode, FeatureKey::PurchaseOrders, FeatureKey::WhatsAppOrdering],
            self::Online, self::Food => [FeatureKey::Barcode, FeatureKey::PurchaseOrders, FeatureKey::WhatsAppOrdering, FeatureKey::OnlineStore, FeatureKey::Couriers],
            self::SalonFitness, self::RepairCentres => [FeatureKey::Barcode, FeatureKey::PurchaseOrders],
            self::Education => [FeatureKey::ResultAlerts],
            self::Company => [FeatureKey::Barcode, FeatureKey::PurchaseOrders, FeatureKey::WhatsAppOrdering],
        };

        $features = [...self::EVERY_GROUP_PLAN_FEATURES, ...$own];

        return array_values(array_filter(FeatureKey::planCases(), fn (FeatureKey $feature) => in_array($feature, $features, true)));
    }

    /** Plan features every group's plans can include. */
    public const EVERY_GROUP_PLAN_FEATURES = [FeatureKey::WhatsAppMessaging, FeatureKey::Social, FeatureKey::Ads, FeatureKey::Import, FeatureKey::Branding, FeatureKey::Payroll];

    /**
     * The limits a plan sold to this group sets: the core limits, less any
     * this group's usage never counts (a food business's bills aren't counted
     * as sales: Entitlements::usage), plus those paired with its features.
     *
     * @return list<LimitKey> in LimitKey::cases() order
     */
    public function planLimits(): array
    {
        $paired = array_filter(array_map(fn (FeatureKey $feature) => $feature->limit(), $this->planFeatures()));

        return array_values(array_filter(LimitKey::cases(), fn (LimitKey $key) => ($key->feature() === null || in_array($key, $paired, true))
            && ! in_array($key, $this->uncountedLimits(), true)));
    }

    /**
     * Limits whose usage this group never counts, so a plan can't meaningfully
     * set them: a food business's bills and platform orders (Entitlements::usage).
     *
     * @return list<LimitKey>
     */
    public function uncountedLimits(): array
    {
        return $this === self::Food ? [LimitKey::SalesPerMonth, LimitKey::OnlineOrdersPerMonth] : [];
    }

    /** @return list<BusinessCategory> the sub-types offered at signup, in display order */
    public function signupCases(): array
    {
        return match ($this) {
            self::Retail => [BusinessCategory::MobileElectronics, BusinessCategory::Kiryana, BusinessCategory::Pharmacy, BusinessCategory::Clothing, BusinessCategory::Other],
            self::Wholesale => [BusinessCategory::Wholesaler, BusinessCategory::Trader, BusinessCategory::Distributor],
            self::Online => [BusinessCategory::SocialSeller, BusinessCategory::DarazSeller, BusinessCategory::OnlineBrand],
            self::SalonFitness => [BusinessCategory::Salon, BusinessCategory::Spa, BusinessCategory::Gym, BusinessCategory::PersonalTraining],
            self::RepairCentres => [BusinessCategory::RepairWorkshop],
            self::Education => [BusinessCategory::School, BusinessCategory::College, BusinessCategory::Academy],
            self::Food => [BusinessCategory::Restaurant, BusinessCategory::HomeKitchen, BusinessCategory::Bakery, BusinessCategory::Catering],
            self::Company => [BusinessCategory::Manufacturer, BusinessCategory::TradingCompany, BusinessCategory::Agency],
        };
    }

    /** The group a sub-type is offered under, or null for one signup no longer offers. */
    public static function of(BusinessCategory $category): ?self
    {
        foreach (self::cases() as $group) {
            if (in_array($category, $group->signupCases(), true)) {
                return $group;
            }
        }

        return null;
    }

    /** @return list<string> every sub-type value signup accepts */
    public static function signupValues(): array
    {
        return array_map(fn (BusinessCategory $c) => $c->value, array_merge(...array_map(fn (self $g) => $g->signupCases(), self::cases())));
    }
}
