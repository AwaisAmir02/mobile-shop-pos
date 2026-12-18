<?php

namespace App\Services\Billing;

use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Enums\SubscriptionInvoiceStatus;
use App\Models\Plan;
use App\Models\PlanMove;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * HisabOKitab moving one shop onto another plan of its kind of business,
 * or onto its own kind's plans from another's after its business type
 * changed (pricing redesign S5, owner decision D5, 2026-12-02; every plan
 * belongs to one group since 2026-12-18). Always one shop, always confirmed by an admin; nothing
 * here runs in bulk or by itself.
 *
 * The move switches plan, features and limits at once. No invoice is made
 * and the billing period carries on: the price only matters at the next
 * renewal invoice, and by default the shop keeps paying what it pays now
 * (saved as custom_plan_price). Refused while an invoice or payment is open
 * (its amount was worked out on the old plan), for another billing interval,
 * or when the shop uses more than the new plan allows.
 */
class PlanMoveService
{
    public function __construct(
        protected Entitlements $entitlements,
        protected PlanChangeService $changes,
    ) {}

    /**
     * Plans the shop can be moved to: those sold to its kind of business,
     * on its billing interval. Hidden plans too
     * (a group's plans can be tried on a shop before they go on sale).
     *
     * @return Collection<int, Plan>
     */
    public function candidates(Shop $shop): Collection
    {
        if (! $this->entitlements->governed($shop)) {
            return collect();
        }

        $group = $shop->businessGroup();

        if ($group === null) {
            return collect();
        }

        return Plan::query()
            ->forGroup($group)
            ->where('billing_interval', $shop->plan_type?->value)
            ->whereKeyNot($shop->plan_id)
            ->ordered()
            ->get();
    }

    /**
     * Why this shop is worth a look, or null: it's on another kind of
     * business's plan (D7).
     */
    public function reason(Shop $shop): ?string
    {
        if (! $this->entitlements->governed($shop) || $shop->plan === null) {
            return null;
        }

        return $shop->planFitsBusiness() ? null : 'Plan doesn’t match business type';
    }

    /**
     * The plan to offer a shop on another kind of business's plan: among its
     * own kind's active plans, the one it fits without going over a limit or
     * losing a feature, nearest to what it pays now. Null when its plan fits
     * or there's nothing to move to.
     */
    public function suggest(Shop $shop): ?Plan
    {
        $pool = $shop->planFitsBusiness() ? collect() : $this->candidates($shop)->filter(fn (Plan $plan) => $plan->is_active);

        $price = (float) $shop->planPrice();

        return $pool->sortBy([
            fn (Plan $a, Plan $b) => ($this->changes->blockers($shop, $a) !== []) <=> ($this->changes->blockers($shop, $b) !== []),
            fn (Plan $a, Plan $b) => count($this->lostFeatures($shop, $a)) <=> count($this->lostFeatures($shop, $b)),
            fn (Plan $a, Plan $b) => abs((float) $a->price - $price) <=> abs((float) $b->price - $price),
            fn (Plan $a, Plan $b) => $a->sort_order <=> $b->sort_order,
        ])->first();
    }

    /**
     * Whether a feature would be on after the move, worked out as
     * Entitlements::syncFeatureFlags will: this shop's override, else an
     * add-on, else the new plan; a plan that doesn't mention it (another
     * group's feature, D2) leaves the shop's switch as it is.
     */
    public function featureAfter(Shop $shop, Plan $plan, FeatureKey $feature): bool
    {
        $flags = $plan->feature_flags ?? [];

        return $this->entitlements->featureOverride($shop, $feature)
            ?? ($this->entitlements->unlockedByAddon($shop, $feature) ? true : (array_key_exists($feature->value, $flags) ? (bool) $flags[$feature->value] : (bool) $shop->{$feature->column()}));
    }

    /** @return list<FeatureKey> features on now that the move would switch off */
    public function lostFeatures(Shop $shop, Plan $plan): array
    {
        return array_values(array_filter(FeatureKey::planCases(), fn (FeatureKey $feature) => (bool) $shop->{$feature->column()} && ! $this->featureAfter($shop, $plan, $feature)));
    }

    /**
     * Side by side, now and after: the price on the next renewal both ways,
     * every limit the new plan sets or that changes, and every plan feature
     * this kind of business uses or that changes.
     */
    public function comparison(Shop $shop, Plan $plan): array
    {
        $limitKeys = $plan->limitCases();

        return [
            'price' => ['now' => $shop->planPrice(), 'kept' => $shop->planPrice(), 'plan' => round((float) $plan->price, 2)],
            'limits' => collect(LimitKey::cases())->map(fn (LimitKey $key) => [
                'key' => $key,
                'now' => $this->entitlements->limit($shop, $key),
                'after' => $this->entitlements->limitOn($shop, $plan, $key),
                'used' => $key->blocksAtLimit() ? $this->entitlements->usage($shop, $key) : null,
            ])->filter(fn (array $row) => in_array($row['key'], $limitKeys, true) || $row['now'] !== $row['after'])->values()->all(),
            'features' => collect(FeatureKey::planCases())->map(fn (FeatureKey $feature) => [
                'key' => $feature,
                'now' => (bool) $shop->{$feature->column()},
                'after' => $this->featureAfter($shop, $plan, $feature),
            ])->filter(fn (array $row) => $shop->groupUses($row['key']) || $row['now'] !== $row['after'])->values()->all(),
        ];
    }

    /** Why this shop can't be moved to $plan now, or null if it can. */
    public function refusal(Shop $shop, Plan $plan): ?string
    {
        if (! $this->entitlements->governed($shop)) {
            return 'This shop isn’t on a plan. Choose one under Subscription instead.';
        }

        if ($plan->id === $shop->plan_id) {
            return 'This shop is already on '.$plan->name.'.';
        }

        if ($plan->business_group !== null && $plan->business_group !== $shop->businessGroup()) {
            return $plan->adminName().' is sold to another kind of business.';
        }

        if ($plan->billing_interval !== $shop->plan_type) {
            return $plan->name.' is billed '.strtolower($plan->billing_interval->label()).' but this shop pays '.strtolower((string) $shop->plan_type?->label()).'. Pick a plan on the same interval.';
        }

        if (SubscriptionPayment::openFor($shop->id)) {
            return 'This shop has a payment open. Confirm or cancel it first, then move the shop.';
        }

        if (($invoice = SubscriptionInvoice::where('shop_id', $shop->id)->where('status', SubscriptionInvoiceStatus::Unpaid->value)->latest('id')->first()) !== null) {
            return 'Invoice '.$invoice->invoice_number.' is unpaid and was priced on the current plan. Settle or cancel it first, then move the shop.';
        }

        if (($blockers = $this->changes->blockers($shop, $plan)) !== []) {
            return $plan->name.' allows fewer than this shop uses: '.collect($blockers)
                ->map(fn (array $b) => number_format($b['used']).' '.$b['key']->unit($b['used']).' against '.number_format($b['limit']))
                ->implode(', ').'. Raise the shop’s limit under Subscription, or pick a bigger plan.';
        }

        return null;
    }

    /**
     * Moves the shop now. With $keepPrice its renewals stay at what it pays
     * today; without, they are the new plan's price. No invoice, no new
     * period; the shop's billing dates are untouched.
     */
    public function move(Shop $shop, Plan $plan, bool $keepPrice, User $admin): PlanMove
    {
        return DB::transaction(function () use ($shop, $plan, $keepPrice, $admin) {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $plan = Plan::findOrFail($plan->id);

            if (($refusal = $this->refusal($shop, $plan)) !== null) {
                throw new RuntimeException($refusal);
            }

            $from = $shop->plan;
            $oldPrice = $shop->planPrice();

            $shop->update([
                'plan_id' => $plan->id,
                'custom_plan_price' => $keepPrice ? $oldPrice : null,
            ]);

            $shop->refresh();
            $this->entitlements->syncFeatureFlags($shop);
            $this->entitlements->forgetMeters($shop);

            return PlanMove::create([
                'shop_id' => $shop->id,
                'from_plan_id' => $from?->id,
                'from_plan_name' => $from?->adminName() ?? 'No plan',
                'to_plan_id' => $plan->id,
                'to_plan_name' => $plan->adminName(),
                'old_price' => $oldPrice,
                'new_price' => $shop->planPrice(),
                'kept_price' => $keepPrice,
                'moved_by' => $admin->id,
            ]);
        });
    }
}
