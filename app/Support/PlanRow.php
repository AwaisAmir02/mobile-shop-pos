<?php

namespace App\Support;

use App\Enums\BusinessCategory;
use App\Enums\CompanyTool;
use App\Enums\CourierTool;
use App\Enums\HealthTool;
use App\Enums\EducationTool;
use App\Enums\FeatureKey;
use App\Enums\FoodTool;
use App\Enums\LimitKey;
use App\Enums\OnlineTool;
use App\Enums\RetailTool;
use App\Enums\ServiceTradeTool;
use App\Enums\SharedTool;
use App\Enums\ShopModule;
use App\Enums\WholesaleTool;

/**
 * One row of a group's Plan editor and pricing card (PlanCatalogue): a core
 * limit (products, staff, sales, branches), a plan feature, a group tool or
 * a Retail counter module. The admin ticks it per plan and may give it a
 * limit; a blank limit is unlimited.
 *
 * A core-limit row keeps no tick of its own: unticked is its LimitKey at
 * its minimum (staff 0 is owner login only, branches 1 is the main branch
 * only), and products and sales are on every plan (alwaysIncluded).
 *
 * $key is what plans.feature_flags, plans.limits and shops.feature_overrides
 * store: a FeatureKey's own value, "tool:<value>" or "module:<value>".
 * $limitKey is the existing LimitKey a feature's number is kept under (and
 * counted by Entitlements); any other countable row keeps its number under
 * $key and is counted by PlanCounters. $audience lists the sub-types that
 * have it when not every sub-type of the group does.
 */
final class PlanRow
{
    /**
     * @param  list<BusinessCategory>  $audience
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly LimitKey|FeatureKey|WholesaleTool|RetailTool|OnlineTool|ServiceTradeTool|EducationTool|FoodTool|CompanyTool|CourierTool|SharedTool|HealthTool|ShopModule $subject,
        public readonly array $audience = [],
        public readonly ?LimitKey $limitKey = null,
    ) {}

    /** The core limit this row is, if it is one. */
    public function core(): ?LimitKey
    {
        return $this->subject instanceof LimitKey ? $this->subject : null;
    }

    /** Products and sales: every plan has them, only their number changes (a shop can't run without products or sales). */
    public function alwaysIncluded(): bool
    {
        return in_array($this->core(), [LimitKey::Products, LimitKey::SalesPerMonth], true);
    }

    public function feature(): ?FeatureKey
    {
        return $this->subject instanceof FeatureKey ? $this->subject : null;
    }

    public function module(): ?ShopModule
    {
        return $this->subject instanceof ShopModule ? $this->subject : null;
    }

    public function isTool(): bool
    {
        return $this->core() === null && $this->feature() === null && $this->module() === null;
    }

    /** Whether a number can go with it: a feature's LimitKey, or a row PlanCounters counts. */
    public function countable(): bool
    {
        return $this->limitKey !== null || PlanCounters::for($this->key) !== null;
    }

    /** Where its number is kept in plans.limits. */
    public function limitStorageKey(): string
    {
        return $this->limitKey?->value ?? $this->key;
    }

    /** "Tables (for restaurants)": the label, with who has it when only some sub-types do. */
    public function displayLabel(): string
    {
        return $this->audience === [] ? $this->label : $this->label.' ('.PlanCatalogue::audienceLabel($this->audience).')';
    }

    /** The lowest number its limit can be while it's ticked: above a core limit's minimum, else 0. */
    public function minimumLimit(): int
    {
        return $this->core() === null ? 0 : $this->core()->minimum() + 1;
    }

    /** "200 food orders a month" or "Unlimited food orders"; null for a row nothing counts. */
    public function amountLabel(?int $limit): ?string
    {
        if ($this->limitKey !== null) {
            return $this->limitKey->amountLabel($limit);
        }

        $counter = PlanCounters::for($this->key);

        if ($counter === null) {
            return null;
        }

        return $limit === null
            ? 'Unlimited '.$counter['units']
            : number_format($limit).' '.($limit === 1 ? $counter['unit'] : $counter['units']).($counter['monthly'] ? ' a month' : '');
    }
}
