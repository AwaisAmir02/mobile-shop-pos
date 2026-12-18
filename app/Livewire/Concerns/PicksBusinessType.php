<?php

namespace App\Livewire\Concerns;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

/**
 * The two-step business picker on signup: a group, then a sub-type in it,
 * and for a service business any related trade it also runs (a salon that is
 * also a spa: BusinessCategory::combinesWith). $businessCategory and
 * $businessAddons are saved; $businessGroup just drives the UI.
 *
 * The plan comes after it (pricing redesign S3): only the plans on offer to
 * the picked group are listed and accepted (Plan::availableTo). The using
 * component declares `public string $planId`.
 */
trait PicksBusinessType
{
    public string $businessGroup = '';

    /** @var list<string> related trades also run, only from BusinessCategory::combinesWith() */
    public array $businessAddons = [];

    /** @return list<string> the addons the chosen category allows */
    protected function chosenBusinessAddons(): array
    {
        return BusinessCategory::tryFrom($this->businessCategory)?->cleanAddons($this->businessAddons) ?? [];
    }

    public function updatedBusinessGroup(): void
    {
        if (BusinessGroup::tryFrom($this->businessGroup) === null) {
            $this->businessGroup = '';
        }

        $category = BusinessCategory::tryFrom($this->businessCategory);

        if ($category === null || $category->group()?->value !== $this->businessGroup) {
            $this->businessCategory = '';
        }

        $this->keepPlanOnOffer();
    }

    public function updatedBusinessCategory(): void
    {
        $this->businessAddons = $this->chosenBusinessAddons();

        $group = BusinessCategory::tryFrom($this->businessCategory)?->group();

        if ($group !== null) {
            $this->businessGroup = $group->value;
        }

        $this->keepPlanOnOffer();
    }

    /**
     * The group the plans are offered for: the chosen type's, else the group
     * picked so far. Null until the visitor picks one.
     */
    protected function pickedGroup(): ?BusinessGroup
    {
        return BusinessCategory::tryFrom($this->businessCategory)?->group() ?? BusinessGroup::tryFrom($this->businessGroup);
    }

    /**
     * The plans this business can sign up to (Plan::availableTo): its group's
     * own active plans (none while it has nothing on sale). Empty until a group is picked,
     * so nobody chooses a price before saying what they run.
     *
     * @return Collection<int, Plan>
     */
    protected function plansOnOffer()
    {
        $group = $this->pickedGroup();

        return $group === null ? Plan::query()->whereRaw('1 = 0')->get() : Plan::availableTo($group);
    }

    /**
     * Starts the form from a pricing-page link: ?plan= picks that plan (and,
     * for a business-type plan, its group); ?group= picks the group.
     */
    protected function startFrom(?string $plan, ?string $group): void
    {
        $linked = $plan !== null ? Plan::active()->find((int) $plan) : null;
        $this->businessGroup = ($linked?->business_group ?? BusinessGroup::fromSlug($group))?->value ?? '';
        $this->planId = $linked ? (string) $linked->id : '';
        $this->keepPlanOnOffer();
    }

    /**
     * A chosen plan stays only while it's on offer for the group; otherwise the
     * group's featured (or first) plan. Before a group is picked nothing is
     * checked, so a plan picked on the pricing page survives until it can be.
     */
    protected function keepPlanOnOffer(): void
    {
        if ($this->pickedGroup() === null) {
            return;
        }

        $plans = $this->plansOnOffer();

        if ($plans->contains('id', (int) $this->planId)) {
            return;
        }

        $this->planId = (string) (($plans->firstWhere('is_featured', true) ?? $plans->first())?->id ?? '');
    }

    /** The plan, if it is (still) on offer to a business of $category: checked again when the shop is created. */
    protected function planOnOfferFor(int $planId, ?string $category): ?Plan
    {
        $group = BusinessCategory::tryFrom((string) $category)?->group();

        return $group === null ? null : Plan::availableTo($group)->firstWhere('id', $planId);
    }

    protected function planRules(): array
    {
        return ['required', 'integer', fn ($attribute, $value, $fail) => $this->planOnOfferFor((int) $value, $this->businessCategory) !== null
            ? null
            : $fail(BusinessCategory::tryFrom($this->businessCategory) === null ? 'Choose your kind of business first, then your plan.' : 'Please choose one of the plans shown.')];
    }

    protected function businessCategoryRules(): array
    {
        return ['required', Rule::in(BusinessGroup::signupValues())];
    }

    protected function businessCategoryMessages(): array
    {
        return [
            'businessCategory.required' => $this->businessGroup === '' ? 'Choose what kind of business you are.' : 'Choose the type of business that fits you best.',
            'businessCategory.in' => 'Choose one of the business types listed.',
        ];
    }
}
