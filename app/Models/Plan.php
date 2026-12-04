<?php

namespace App\Models;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Enums\PlanType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    protected $fillable = [
        'business_group',
        'name',
        'tagline',
        'price',
        'billing_interval',
        'trial_days',
        'features',
        'limits',
        'feature_flags',
        'is_active',
        'is_featured',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'business_group' => BusinessGroup::class,
            'price' => 'decimal:2',
            'billing_interval' => PlanType::class,
            'trial_days' => 'integer',
            'features' => 'array',
            'limits' => 'array',
            'feature_flags' => 'array',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * A group plan keeps only its group's features and limits, whoever saves
     * it, so it can never switch a feature outside its group: a shop moved
     * onto it keeps its own switch for those (owner decision D2, 2026-12-02).
     * A universal plan (no group) is saved exactly as given.
     */
    protected static function booted(): void
    {
        static::saving(function (self $plan) {
            if ($plan->business_group === null) {
                return;
            }

            $features = array_column($plan->featureCases(), 'value');
            $limits = array_column($plan->limitCases(), 'value');

            $plan->feature_flags = array_intersect_key($plan->feature_flags ?? [], array_flip($features));
            $plan->limits = array_intersect_key($plan->limits ?? [], array_flip($limits));
        });
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    /** Plans sold to $group, or the universal ones for null. */
    public function scopeForGroup(Builder $query, ?BusinessGroup $group): Builder
    {
        return $group === null ? $query->whereNull('business_group') : $query->where('business_group', $group->value);
    }

    /**
     * The active plans a business in $group can sign up to: its group's own
     * plans when it has any active, otherwise the universal plans (owner
     * decision D3). Null (a group not yet chosen) gets the universal plans.
     *
     * @return Collection<int, self>
     */
    public static function availableTo(?BusinessGroup $group)
    {
        if ($group !== null) {
            $own = self::active()->forGroup($group)->ordered()->get();

            if ($own->isNotEmpty()) {
                return $own;
            }
        }

        return self::active()->forGroup(null)->ordered()->get();
    }

    public function isUniversal(): bool
    {
        return $this->business_group === null;
    }

    /** "Universal" or the group's label, for admin screens where names repeat across groups. */
    public function groupLabel(): string
    {
        return $this->business_group?->label() ?? 'Universal';
    }

    /** "Business · Schools & academies": plan names may repeat across groups, so admin screens say both. */
    public function adminName(): string
    {
        return $this->name.' · '.$this->groupLabel();
    }

    /**
     * The features this plan can include: its group's, or every plan feature.
     * $audience narrows a universal plan to what one group uses, for showing it
     * to that group; it never changes what the plan switches on.
     *
     * @return array<int, FeatureKey>
     */
    public function featureCases(?BusinessGroup $audience = null): array
    {
        return ($this->business_group ?? $audience)?->planFeatures() ?? FeatureKey::planCases();
    }

    /** @return array<int, LimitKey> the limits this plan sets: its group's, or every limit ($audience as featureCases) */
    public function limitCases(?BusinessGroup $audience = null): array
    {
        return ($this->business_group ?? $audience)?->planLimits() ?? LimitKey::cases();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** The plan's limit for $key; null (or a key the plan never set) is unlimited. */
    public function limitFor(LimitKey $key): ?int
    {
        $value = ($this->limits ?? [])[$key->value] ?? null;

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Whether the plan really gives this feature: ticked, and not capped at
     * zero (a feature allowed 0 uses a month can't be used).
     */
    public function includes(FeatureKey $feature): bool
    {
        return (bool) (($this->feature_flags ?? [])[$feature->value] ?? false)
            && ($feature->limit() === null || $this->limitFor($feature->limit()) !== 0);
    }

    /** @return array<int, FeatureKey> */
    public function includedFeatures(): array
    {
        return array_values(array_filter(FeatureKey::pricingOrder(), fn (FeatureKey $feature) => $this->includes($feature)));
    }

    /**
     * Features at least one of $plans includes. The pricing page lists only
     * these as "not included" on the plans that lack them; a feature no plan
     * sells isn't mentioned at all.
     *
     * @param  iterable<int, self>  $plans
     * @return array<int, FeatureKey>
     */
    public static function offeredFeatures(iterable $plans): array
    {
        $offered = collect($plans)->flatMap(fn (self $plan) => $plan->includedFeatures());

        return array_values(array_filter(FeatureKey::pricingOrder(), fn (FeatureKey $feature) => $offered->contains($feature)));
    }

    /**
     * The plan's lines on the pricing page and at signup, built from its
     * limits and features so they can't drift from what the plan does:
     * core limits first, then the features it includes (with their limit
     * when they have one), then the offered ones it doesn't.
     *
     * @param  array<int, FeatureKey>|null  $offered  features to show as "not included" when missing; null shows every feature the plan can include
     * @param  BusinessGroup|null  $audience  the group a universal plan is shown to, so it lists only what that group uses
     * @return array<int, array{label: string, detail: ?string, included: bool}>
     */
    public function pricingLines(?array $offered = null, ?BusinessGroup $audience = null): array
    {
        // A group plan lists only its group's limits and features (universal plans: all of them, unless shown to one group).
        $limitCases = $this->limitCases($audience);
        $core = array_values(array_filter(LimitKey::core(), fn (LimitKey $key) => in_array($key, $limitCases, true)));
        $lines = array_map(fn (LimitKey $key) => ['label' => $key->amountLabel($this->limitFor($key)), 'detail' => null, 'included' => true], $core);
        $missing = [];
        $features = $this->featureCases($audience);

        foreach (array_filter(FeatureKey::pricingOrder(), fn (FeatureKey $feature) => in_array($feature, $features, true)) as $feature) {
            $included = $this->includes($feature);

            if (! $included && $offered !== null && ! in_array($feature, $offered, true)) {
                continue;
            }

            if (! $included) {
                $missing[] = ['label' => $feature->label(), 'detail' => null, 'included' => false];

                continue;
            }

            $limit = $feature->limit();
            $lines[] = ['label' => $feature->label(), 'detail' => $limit?->amountLabel($this->limitFor($limit)), 'included' => true];
        }

        return [...$lines, ...$missing];
    }

    public function intervalLabel(): string
    {
        return $this->billing_interval === PlanType::Yearly ? 'year' : 'month';
    }

    public function priceLabel(): string
    {
        return 'Rs '.number_format((float) $this->price, fmod((float) $this->price, 1.0) === 0.0 ? 0 : 2);
    }
}
