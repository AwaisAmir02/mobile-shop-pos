<?php

namespace App\Models;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Enums\PlanType;
use App\Support\PlanCatalogue;
use App\Support\PlanRow;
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
     * Every plan is sold to one group (owner, 2026-12-18); a plan with no
     * group exists only in tests' billing fixtures and is saved as given.
     */
    protected static function booted(): void
    {
        static::saving(function (self $plan) {
            if ($plan->business_group === null) {
                return;
            }

            $rows = PlanCatalogue::rowsFor($plan->business_group);
            $features = array_map(fn (PlanRow $row) => $row->key, $rows);
            $limits = [...array_column($plan->limitCases(), 'value'), ...array_map(fn (PlanRow $row) => $row->limitStorageKey(), array_filter($rows, fn (PlanRow $row) => $row->countable()))];

            $plan->feature_flags = array_intersect_key($plan->feature_flags ?? [], array_flip($features));
            $plan->limits = array_intersect_key($plan->limits ?? [], array_flip($limits));
        });
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    /** Plans sold to $group. */
    public function scopeForGroup(Builder $query, BusinessGroup $group): Builder
    {
        return $query->where('business_group', $group->value);
    }

    /**
     * The active plans a business in $group can sign up to: only its group's
     * own (owner, 2026-12-18: no universal plans). None for a group not yet
     * chosen, or a group with nothing on sale.
     *
     * @return Collection<int, self>
     */
    public static function availableTo(?BusinessGroup $group)
    {
        return $group === null ? new Collection : self::active()->forGroup($group)->ordered()->get();
    }

    /** The group's label, for admin screens where plan names repeat across groups. */
    public function groupLabel(): string
    {
        return $this->business_group?->label() ?? 'No business type';
    }

    /** "Business · Schools & academies": plan names may repeat across groups, so admin screens say both. */
    public function adminName(): string
    {
        return $this->name.' · '.$this->groupLabel();
    }

    /**
     * The features this plan can include: its group's (every plan feature for
     * a test fixture with no group).
     *
     * @return array<int, FeatureKey>
     */
    public function featureCases(): array
    {
        return $this->business_group?->planFeatures() ?? FeatureKey::planCases();
    }

    /** @return array<int, LimitKey> the limits this plan sets: its group's (every limit with no group) */
    public function limitCases(): array
    {
        return $this->business_group?->planLimits() ?? LimitKey::cases();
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

    /** @return list<PlanRow> the rows this plan switches for its shops: its group's (none for a test fixture with no group) */
    public function rows(): array
    {
        return $this->business_group === null ? [] : PlanCatalogue::rowsFor($this->business_group);
    }

    /** @return list<PlanRow> every row the plan lists, core limits first (PlanCatalogue::listFor): the editor and pricing card */
    public function listedRows(): array
    {
        return $this->business_group === null ? [] : PlanCatalogue::listFor($this->business_group);
    }

    /** The plan's limit on a row: its LimitKey's for a feature, else the number kept under the row's key; null is unlimited. */
    public function rowLimit(PlanRow $row): ?int
    {
        if (! $row->countable()) {
            return null;
        }

        $value = ($this->limits ?? [])[$row->limitStorageKey()] ?? null;

        return $value === null || $value === '' ? null : (int) $value;
    }

    /**
     * Whether the plan gives this row: ticked and not capped at zero. A tool
     * or module row the plan doesn't mention (saved before the row existed)
     * is given; a feature row follows includes().
     */
    public function includesRow(PlanRow $row): bool
    {
        // A core limit is unticked by sitting at its minimum: staff 0, branches 1.
        if (($core = $row->core()) !== null) {
            return $row->alwaysIncluded() || ($limit = $this->limitFor($core)) === null || $limit > $core->minimum();
        }

        if (($feature = $row->feature()) !== null) {
            return $this->includes($feature);
        }

        return (bool) (($this->feature_flags ?? [])[$row->key] ?? true) && $this->rowLimit($row) !== 0;
    }

    /**
     * Whether the plan really gives this feature: ticked, and not capped at
     * zero (a feature allowed 0 uses a month can't be used).
     */
    public function includes(FeatureKey $feature): bool
    {
        $own = ($this->limits ?? [])[$feature->value] ?? null;

        return (bool) (($this->feature_flags ?? [])[$feature->value] ?? false)
            && ($feature->limit() === null ? ($own === null || $own === '' || (int) $own !== 0) : $this->limitFor($feature->limit()) !== 0);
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
     * The plan's lines on the pricing page, at signup and in the admin list,
     * built from its limits and rows so they can't drift from what the plan
     * does: every row of its group it includes (a core limit as its amount,
     * "500 products"; another row with its limit when it has one), then every
     * row it doesn't, shown struck through (owner, 2026-12-18).
     *
     * @param  array<int, FeatureKey>|null  $offered  a plan with no group (tests only): features to show as "not included" when missing
     * @return array<int, array{key: ?string, label: string, detail: ?string, included: bool}>
     */
    public function pricingLines(?array $offered = null): array
    {
        $lines = [];
        $missing = [];

        if ($this->business_group !== null) {
            foreach ($this->listedRows() as $row) {
                if ($row->core() !== null && $this->includesRow($row)) {
                    $audience = $row->audience === [] ? '' : ' ('.PlanCatalogue::audienceLabel($row->audience).')';
                    $lines[] = ['key' => $row->key, 'label' => $row->core()->amountLabel($this->limitFor($row->core())).$audience, 'detail' => null, 'included' => true];
                } elseif ($this->includesRow($row)) {
                    $lines[] = ['key' => $row->key, 'label' => $row->displayLabel(), 'detail' => $row->amountLabel($this->rowLimit($row)), 'included' => true];
                } else {
                    $missing[] = ['key' => $row->key, 'label' => $row->displayLabel(), 'detail' => null, 'included' => false];
                }
            }

            return [...$lines, ...$missing];
        }

        // A plan with no group (tests' billing fixtures): every core limit, then its features.
        $limitCases = $this->limitCases();
        $core = array_values(array_filter(LimitKey::core(), fn (LimitKey $key) => in_array($key, $limitCases, true)));
        $lines = array_map(fn (LimitKey $key) => ['key' => null, 'label' => $key->amountLabel($this->limitFor($key)), 'detail' => null, 'included' => true], $core);
        $features = $this->featureCases();

        foreach (array_filter(FeatureKey::pricingOrder(), fn (FeatureKey $feature) => in_array($feature, $features, true)) as $feature) {
            $included = $this->includes($feature);

            if (! $included && $offered !== null && ! in_array($feature, $offered, true)) {
                continue;
            }

            if (! $included) {
                $missing[] = ['key' => $feature->value, 'label' => $feature->label(), 'detail' => null, 'included' => false];

                continue;
            }

            $limit = $feature->limit();
            $lines[] = ['key' => $feature->value, 'label' => $feature->label(), 'detail' => $limit?->amountLabel($this->limitFor($limit)), 'included' => true];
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
