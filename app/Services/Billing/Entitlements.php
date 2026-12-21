<?php

namespace App\Services\Billing;

use App\Enums\AddonKind;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Enums\NotificationStatus;
use App\Enums\PostKind;
use App\Enums\SaleStatus;
use App\Enums\StoreOrderStatus;
use App\Exceptions\UsageLimitReached;
use App\Models\Branch;
use App\Models\CustomerNotification;
use App\Models\MarketingPost;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\ShopAddon;
use App\Models\StoreOrder;
use App\Models\User;
use App\Models\WhatsAppOrder;
use App\Support\PlanCatalogue;
use App\Support\PlanCounters;
use App\Support\PlanRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class Entitlements
{
    public const TIMEZONE = 'Asia/Karachi';

    public const WARNING_PERCENT = 80;

    public function governed(Shop $shop): bool
    {
        return $shop->plan_id !== null;
    }

    public function limit(Shop $shop, LimitKey $key): ?int
    {
        if (! $this->governed($shop)) {
            return null;
        }

        return $this->limitOn($shop, $this->plan($shop), $key);
    }

    /**
     * What $shop's limit would be on $plan: the shop's own override first,
     * else the plan's limit, plus any add-on packs in effect. Used for the
     * current plan and to check a plan the owner wants to switch to.
     */
    public function limitOn(Shop $shop, ?Plan $plan, LimitKey $key): ?int
    {
        $overrides = $shop->limit_overrides ?? [];
        $planLimits = $plan?->limits ?? [];

        $base = array_key_exists($key->value, $overrides) ? $overrides[$key->value] : ($planLimits[$key->value] ?? null);

        if ($base === null) {
            return null;
        }

        return (int) $base + $this->addonQuantity($shop, $key);
    }

    protected function addonQuantity(Shop $shop, LimitKey $key): int
    {
        return (int) ShopAddon::where('shop_id', $shop->id)
            ->where('kind', AddonKind::LimitPack->value)
            ->where('limit_key', $key->value)
            ->inEffect()
            ->sum('quantity');
    }

    public function unlockedByAddon(Shop $shop, FeatureKey $feature): bool
    {
        return ShopAddon::where('shop_id', $shop->id)
            ->where('kind', AddonKind::FeatureUnlock->value)
            ->whereJsonContains('feature_keys', $feature->value)
            ->inEffect()
            ->exists();
    }

    public function monthRange(): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);

        return [$now->startOfMonth()->utc(), $now->endOfMonth()->utc()];
    }

    public function usage(Shop $shop, LimitKey $key): int
    {
        [$start, $end] = $this->monthRange();

        return match ($key) {
            // A variant group counts as one product, however many variants it has.
            LimitKey::Products => (int) Product::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNull('archived_at')
                ->selectRaw('COUNT(*) - COUNT(product_group_id) + COUNT(DISTINCT product_group_id) as aggregate')
                ->value('aggregate'),
            // A courier's riders sign in to their own parcels only and don't count (owner, 2026-12-21).
            LimitKey::StaffUsers => User::where('shop_id', $shop->id)->where('is_owner', false)->where('is_rider', false)->where('is_active', true)->count(),
            // A school's fee vouchers don't count: they are its monthly bills, not counter sales (owner, 2026-11-28).
            // Nor do a food business's bills (owner, 2026-11-28): a kitchen makes hundreds a day.
            // A courier's plan counts parcels; its bills are its shippers' charges (owner, 2026-12-21).
            LimitKey::SalesPerMonth => $shop->isFood() || $shop->isCourier() ? 0 : Sale::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', '!=', SaleStatus::Cancelled->value)->where('source', '!=', \App\Enums\SaleSource::FeeVoucher->value)->whereBetween('created_at', [$start, $end])->count(),
            LimitKey::WhatsAppMessagesPerMonth => CustomerNotification::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', NotificationStatus::Sent->value)->whereBetween('created_at', [$start, $end])->count(),
            LimitKey::Branches => Branch::withoutGlobalScopes()->where('shop_id', $shop->id)->whereNull('archived_at')->count(),
            // Orders the customer placed (Confirm tapped) this month, whatever the shop did with them.
            LimitKey::WhatsAppOrdersPerMonth => WhatsAppOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->whereBetween('submitted_at', [$start, $end])->count(),
            // Accepted, not received: an order the customer already bought is always stored.
            // A food business's platform orders don't count either (Food group P2).
            LimitKey::OnlineOrdersPerMonth => $shop->isFood() ? 0 : StoreOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', StoreOrderStatus::Accepted->value)->whereBetween('decided_at', [$start, $end])->count(),
            LimitKey::MarketingPostsPerMonth => MarketingPost::withoutGlobalScopes()->where('shop_id', $shop->id)->where('kind', '!=', PostKind::QrCode->value)->whereBetween('created_at', [$start, $end])->count(),
        };
    }

    public function remaining(Shop $shop, LimitKey $key): ?int
    {
        $limit = $this->limit($shop, $key);

        return $limit === null ? null : max(0, $limit - $this->usage($shop, $key));
    }

    public function allows(Shop $shop, LimitKey $key, int $adding = 1): bool
    {
        $limit = $this->limit($shop, $key);

        return $limit === null || $this->usage($shop, $key) + $adding <= $limit;
    }

    public function ensureCanAdd(Shop $shop, LimitKey $key, int $adding = 1): void
    {
        if ($key->blocksAtLimit() && ! $this->allows($shop, $key, $adding)) {
            throw new UsageLimitReached($key, (int) $this->limit($shop, $key));
        }
    }

    /**
     * $everyLimit keeps the Branches meter for a single-branch shop; only
     * the owner's Plan & Usage screen asks for that, always fresh.
     */
    public function meters(Shop $shop, bool $fresh = false, bool $everyLimit = false): array
    {
        if (! $this->governed($shop)) {
            return [];
        }

        $build = fn () => collect(LimitKey::cases())
            // A limit whose feature the shop can't use has nothing to count: no "0 / Unlimited" for it.
            ->filter(fn (LimitKey $key) => $this->limitInUse($shop, $key))
            ->map(fn (LimitKey $key) => $this->meter($shop, $key))
            // A single-branch shop gets no branch meter, banner or admin alert.
            ->reject(fn (array $meter) => $meter['key'] === LimitKey::Branches->value && $meter['used'] <= 1 && ! $everyLimit)
            ->values()
            ->all();

        return $fresh || $everyLimit ? $build() : Cache::remember('entitlement-meters:'.$shop->id, 60, $build);
    }

    /**
     * Whether the shop can use what this limit counts right now. Core limits
     * always; a feature's limit only while that feature is on for the shop
     * (plan, add-on or admin override, as the shop's column already says).
     * Marketing posts can be made with WhatsApp alone as well as with
     * Facebook & Instagram posting, the same rule the Marketing screens use.
     */
    public function limitInUse(Shop $shop, LimitKey $key): bool
    {
        if ($key === LimitKey::MarketingPostsPerMonth) {
            return $shop->usesWhatsApp() || (bool) $shop->social_enabled;
        }

        $feature = $key->feature();

        return $feature === null || (bool) $shop->{$feature->column()};
    }

    /** One limit's meter, always fresh (meters() lists them all, cached). */
    public function meter(Shop $shop, LimitKey $key): array
    {
        $limit = $this->limit($shop, $key);
        $used = $this->usage($shop, $key);
        $percent = $limit === null ? 0 : ($limit === 0 ? ($used > 0 ? 100 : 0) : (int) min(100, round($used / $limit * 100)));

        return [
            'key' => $key->value,
            'label' => $key->label(),
            'used' => $used,
            'limit' => $limit,
            'percent' => $percent,
            'state' => $limit === null ? 'ok' : ($used >= $limit ? 'full' : ($percent >= self::WARNING_PERCENT ? 'warning' : 'ok')),
            'over' => $limit !== null && $used > $limit,
            'alarm' => $key->alarmsAtLimit(),
        ];
    }

    /**
     * Each feature as the shop has it now, and why: 'hisabokitab' (an admin
     * override, or a shop with no plan), 'addon' (an unlock in effect, with
     * its latest end date; null means it doesn't end) or 'plan'. Follows the
     * same order as syncFeatureFlags().
     *
     * @return array<int, array{key: FeatureKey, label: string, on: bool, source: string, until: ?\Carbon\CarbonInterface}>
     */
    public function features(Shop $shop): array
    {
        return collect(FeatureKey::cases())->map(function (FeatureKey $feature) use ($shop) {
            $row = ['key' => $feature, 'label' => $feature->label(), 'on' => (bool) $shop->{$feature->column()}, 'source' => 'plan', 'until' => null];

            if (! $this->governed($shop) || ! $feature->planControlled() || ($override = $this->featureOverride($shop, $feature)) !== null) {
                return array_merge($row, ['on' => $override ?? $row['on'], 'source' => 'hisabokitab']);
            }

            $unlocks = ShopAddon::where('shop_id', $shop->id)
                ->where('kind', AddonKind::FeatureUnlock->value)
                ->whereJsonContains('feature_keys', $feature->value)
                ->inEffect()
                ->get('ends_at');

            if ($unlocks->isNotEmpty()) {
                return array_merge($row, ['on' => true, 'source' => 'addon', 'until' => $unlocks->contains(fn (ShopAddon $a) => $a->ends_at === null) ? null : $unlocks->max('ends_at')]);
            }

            $planned = $this->planFeature($shop, $feature);

            // A plan that says nothing about a feature leaves the shop's own
            // switch alone, so an "on" there was set by HisabOKitab.
            return $planned === null && $row['on'] ? array_merge($row, ['source' => 'hisabokitab']) : array_merge($row, ['on' => $planned ?? false]);
        })->all();
    }

    public function forgetMeters(Shop $shop): void
    {
        Cache::forget('entitlement-meters:'.$shop->id);
    }

    public function planFeature(Shop $shop, FeatureKey $feature): ?bool
    {
        $flags = $this->plan($shop)?->feature_flags ?? [];

        return array_key_exists($feature->value, $flags) ? (bool) $flags[$feature->value] : null;
    }

    /** Whether the plan switches on every one of $features (an add-on would add nothing). */
    public function planIncludesAll(Shop $shop, iterable $features): bool
    {
        $features = collect($features);

        return $features->isNotEmpty() && $features->every(fn (FeatureKey $feature) => $this->planFeature($shop, $feature) === true);
    }

    public function featureOverride(Shop $shop, FeatureKey $feature): ?bool
    {
        $overrides = $shop->feature_overrides ?? [];

        return array_key_exists($feature->value, $overrides) ? (bool) $overrides[$feature->value] : null;
    }

    public function syncFeatureFlags(Shop $shop): void
    {
        if (! $this->governed($shop)) {
            return;
        }

        foreach (FeatureKey::planCases() as $feature) {
            $value = $this->featureOverride($shop, $feature) ?? ($this->unlockedByAddon($shop, $feature) ? true : $this->planFeature($shop, $feature));

            if ($value !== null) {
                $shop->{$feature->column()} = $value;
            }
        }

        if ($shop->isDirty()) {
            $shop->save();
        }
    }

    public function setFeatureOverride(Shop $shop, FeatureKey $feature, ?bool $value): void
    {
        $overrides = $shop->feature_overrides ?? [];

        if ($value === null) {
            unset($overrides[$feature->value]);
        } else {
            $overrides[$feature->value] = $value;
        }

        $shop->feature_overrides = $overrides === [] ? null : $overrides;

        if ($value !== null) {
            $shop->{$feature->column()} = $value;
        }

        $shop->save();
        $this->syncFeatureFlags($shop);
    }

    public function syncPlan(Plan $plan): void
    {
        Shop::where('plan_id', $plan->id)->each(function (Shop $shop) {
            $this->syncFeatureFlags($shop);
            $this->forgetMeters($shop);
        });
    }

    /**
     * A plan row's limit for the shop: a feature's LimitKey as limit(), else
     * HisabOKitab's number for this shop (limit_overrides, under the row's
     * key; blank there is unlimited) or the plan's. Null is unlimited.
     */
    public function rowLimit(Shop $shop, PlanRow $row): ?int
    {
        if ($row->limitKey !== null) {
            return $this->limit($shop, $row->limitKey);
        }

        if (! $this->governed($shop) || ! $row->countable()) {
            return null;
        }

        $overrides = $shop->limit_overrides ?? [];

        if (array_key_exists($row->key, $overrides)) {
            return $overrides[$row->key] === null || $overrides[$row->key] === '' ? null : (int) $overrides[$row->key];
        }

        return $this->plan($shop)?->rowLimit($row);
    }

    public function rowUsage(Shop $shop, PlanRow $row): ?int
    {
        return match (true) {
            $row->limitKey !== null => $this->usage($shop, $row->limitKey),
            PlanCounters::for($row->key) !== null => PlanCounters::usage($shop->id, $row->key),
            default => null,
        };
    }

    /**
     * Every row of the shop's plan, as the shop has it now, and why: 'plan',
     * or 'hisabokitab' (this shop's override). For the admin shop page and
     * the owner's Plan & Usage screen. Empty with no plan or a plan with no
     * group; a feature row's on/off is the shop's column, as features() says.
     *
     * @return list<array{row: PlanRow, on: bool, source: string, override: ?bool, limit: ?int, used: ?int}>
     */
    public function rows(Shop $shop): array
    {
        $plan = $this->plan($shop);

        if ($plan?->business_group === null) {
            return [];
        }

        $overrides = $shop->feature_overrides ?? [];

        return array_map(function (PlanRow $row) use ($shop, $overrides) {
            $override = array_key_exists($row->key, $overrides) ? (bool) $overrides[$row->key] : null;

            return [
                'row' => $row,
                'on' => $row->feature() !== null ? (bool) $shop->{$row->feature()->column()} : $shop->planAllowsRow($row->key),
                'source' => $override === null ? 'plan' : 'hisabokitab',
                'override' => $override,
                'limit' => $this->rowLimit($shop, $row),
                'used' => $row->countable() ? $this->rowUsage($shop, $row) : null,
            ];
        }, $plan->rows());
    }

    /** HisabOKitab turning a tool or module row on or off for one shop, or back to its plan (null). */
    public function setRowOverride(Shop $shop, string $key, ?bool $value): void
    {
        $overrides = $shop->feature_overrides ?? [];

        if ($value === null) {
            unset($overrides[$key]);
        } else {
            $overrides[$key] = $value;
        }

        $shop->feature_overrides = $overrides === [] ? null : $overrides;
        $shop->save();
        $this->forgetMeters($shop);
    }

    protected function plan(Shop $shop): ?Plan
    {
        return $shop->plan_id ? $shop->plan()->first() : null;
    }
}
