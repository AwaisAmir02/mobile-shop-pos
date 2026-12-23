<?php

namespace App\Enums;

use App\Models\Shop;

/** What a commission rule pays on. The most specific rule for a line wins (StaffEarnings::ruleFor). */
enum CommissionTarget: string
{
    case Service = 'service';
    case ServiceCategory = 'service_category';
    case AllServices = 'all_services';
    case MembershipPlan = 'membership_plan';
    case AllMemberships = 'all_memberships';
    case Products = 'products';
    /** A doctor's consultations (Hospitals & Clinics): their share of each visit's fee. */
    case Consultations = 'consultations';

    public function label(): string
    {
        return match ($this) {
            self::Service => 'One service',
            self::ServiceCategory => 'A service category',
            self::AllServices => 'All services',
            self::MembershipPlan => 'One membership or package',
            self::AllMemberships => 'All memberships and packages',
            self::Products => 'Products sold',
            self::Consultations => 'Consultations (doctor\'s share)',
        };
    }

    /** Higher wins when two rules match the same line. */
    public function specificity(): int
    {
        return match ($this) {
            self::Service, self::MembershipPlan => 3,
            self::ServiceCategory => 2,
            self::AllServices, self::AllMemberships, self::Products, self::Consultations => 1,
        };
    }

    /** @return list<self> what a rule can pay on at this shop: consultations only at a clinic or hospital */
    public static function forShop(?Shop $shop): array
    {
        return array_values(array_filter(self::cases(), fn (self $target) => $target !== self::Consultations || (bool) $shop?->isHealth()));
    }

    public function needsTarget(): bool
    {
        return in_array($this, [self::Service, self::ServiceCategory, self::MembershipPlan], true);
    }
}
