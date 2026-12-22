<?php

use App\Enums\BusinessGroup;
use App\Enums\LimitKey;
use App\Enums\PlanType;
use App\Livewire\Concerns\Toasts;
use App\Models\Plan;
use App\Services\Billing\Entitlements;
use App\Support\CompanyPlanRows;
use App\Support\PlanCatalogue;
use App\Support\PlanRow;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Plans')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;

    /**
     * Goes up each time the form is reset or filled. x-ui.select only updates
     * its label when the user picks, so the form's dropdowns are keyed on this:
     * they are rebuilt, with the right label, whenever we set their values.
     */
    #[Locked]
    public int $formVersion = 0;

    /** The business group the plan is sold to (required: every plan belongs to one). Picked first. */
    public string $businessGroup = '';

    /** True while editing a plan that shops are on: its group can't change under them. */
    public bool $groupLocked = false;

    public string $name = '';
    public string $tagline = '';
    public string $price = '';
    public string $billingInterval = 'monthly';
    public string $trialDays = '15';
    public bool $isActive = true;
    public bool $isFeatured = false;

    /** Numbers by where they're kept (PlanRow::limitStorageKey); '' is unlimited. */
    public array $limits = [];

    /** Ticks by row key (PlanCatalogue::listFor): core limits, features, "tool:…" and "module:…". A core limit's tick is saved as its number. */
    public array $featureFlags = [];

    /**
     * "Has a usage limit?" for each countable row, by where its number is
     * kept. Only a view of $limits: it starts on when the row has a number,
     * and turning it off clears the number, which saves as unlimited (null).
     */
    public array $limited = [];

    protected function authorizeSuperAdmin(): void
    {
        abort_unless(Auth::user()?->is_super_admin, 403);
    }

    protected function resetForm(): void
    {
        $this->resetValidation();
        $this->formVersion++;
        $this->reset(['editingId', 'businessGroup', 'groupLocked', 'name', 'tagline', 'price', 'isFeatured', 'trialDays', 'limits', 'featureFlags', 'limited']);
        $this->billingInterval = PlanType::Monthly->value;
        $this->isActive = true;
    }

    protected function chosenGroup(): ?BusinessGroup
    {
        return BusinessGroup::tryFrom($this->businessGroup);
    }

    /** @return list<PlanRow> the chosen group's rows, core limits first (none until one is picked) */
    protected function formRows(): array
    {
        return ($group = $this->chosenGroup()) === null ? [] : PlanCatalogue::listFor($group);
    }

    /** @return array<string, PlanRow> the countable rows by where their number is kept */
    protected function countableRows(): array
    {
        return collect($this->formRows())->filter(fn (PlanRow $row) => $row->countable())->keyBy(fn (PlanRow $row) => $row->limitStorageKey())->all();
    }

    /** @return list<string> every number the form keeps */
    protected function formLimitKeys(): array
    {
        return array_keys($this->countableRows());
    }

    /** Whether a row is ticked on the form; products and sales always are. */
    protected function ticked(PlanRow $row): bool
    {
        return $row->alwaysIncluded() || (bool) ($this->featureFlags[$row->key] ?? false);
    }

    /**
     * The chosen group's rows as a new plan starts: tools and counter modules
     * ticked (they came free with every plan until 2026-12-18) except
     * CompanyPlanRows' tools, features unticked, every number blank. A row
     * already on the form keeps its value.
     */
    protected function fillRows(): void
    {
        $byHand = CompanyPlanRows::tickedByHand();

        foreach ($this->formRows() as $row) {
            $this->featureFlags[$row->key] ??= $row->feature() === null && ! in_array($row->key, $byHand, true);
        }

        foreach ($this->formLimitKeys() as $key) {
            $this->limits[$key] ??= '';
            $this->limited[$key] ??= $this->limits[$key] !== '';
        }
    }

    /**
     * A new plan starts hidden: a group's pricing page and signup list its
     * active plans, so a plan is shown only once it is ready.
     */
    public function updatedBusinessGroup(): void
    {
        if ($this->groupLocked) {
            $this->businessGroup = Plan::find($this->editingId)?->business_group?->value ?? '';

            return;
        }

        if ($this->chosenGroup() === null) {
            $this->businessGroup = '';
        }

        if ($this->editingId === null) {
            $this->isActive = false;
        }

        $this->fillRows();
    }

    public function updatedLimited($value, string $key): void
    {
        if (! $value) {
            $this->limits[$key] = '';
            $this->resetValidation('limits.'.$key);
        }
    }

    public function openCreate(): void
    {
        $this->authorizeSuperAdmin();
        $this->resetForm();
        $this->dispatch('open-modal', name: 'plan-form');
    }

    public function openEdit(int $id): void
    {
        $this->authorizeSuperAdmin();
        $this->resetForm();

        $plan = Plan::withCount('shops')->findOrFail($id);
        $this->editingId = $plan->id;
        $this->businessGroup = $plan->business_group?->value ?? '';
        $this->groupLocked = $plan->shops_count > 0;
        $this->name = $plan->name;
        $this->tagline = (string) $plan->tagline;
        $this->price = (string) (float) $plan->price;
        $this->billingInterval = $plan->billing_interval->value;
        $this->trialDays = (string) $plan->trial_days;
        $this->isActive = $plan->is_active;
        $this->isFeatured = $plan->is_featured;

        foreach ($this->formRows() as $row) {
            // A tool row the plan doesn't mention yet is given (Plan::includesRow); a feature isn't; a core limit is unless at its minimum.
            $this->featureFlags[$row->key] = $row->core() !== null ? $plan->includesRow($row) : (bool) (($plan->feature_flags ?? [])[$row->key] ?? $row->feature() === null);
        }

        foreach ($this->countableRows() as $key => $row) {
            $value = ($plan->limits ?? [])[$key] ?? null;
            // An unticked core limit's number is its minimum, not a limit to show.
            $this->limits[$key] = $value === null || ($row->core() !== null && ! $this->featureFlags[$row->key]) ? '' : (string) $value;
            $this->limited[$key] = $this->limits[$key] !== '';
        }

        $this->dispatch('open-modal', name: 'plan-form');
    }

    /**
     * The form's numbers as the plan keeps them: anything not a valid number
     * yet is unlimited, and an unticked core limit is its minimum (staff 0,
     * branches 1).
     */
    protected function formLimitValues(bool $strict = false): array
    {
        return collect($this->countableRows())->map(fn (PlanRow $row, string $key) => match (true) {
            $row->core() !== null && ! $this->ticked($row) => $row->core()->minimum(),
            ($this->limits[$key] ?? '') === '' => null,
            $strict => (int) $this->limits[$key],
            default => is_numeric($this->limits[$key]) ? max($row->minimumLimit(), (int) $this->limits[$key]) : null,
        })->all();
    }

    /** @return array<string, bool> the ticks the plan keeps: every row but the core limits, whose tick is their number */
    protected function formFlagValues(): array
    {
        return collect($this->formRows())->reject(fn (PlanRow $row) => $row->core() !== null)
            ->mapWithKeys(fn (PlanRow $row) => [$row->key => (bool) ($this->featureFlags[$row->key] ?? false)])->all();
    }

    /** The form as an unsaved plan, for the pricing preview. */
    protected function draftPlan(): Plan
    {
        return new Plan([
            'business_group' => $this->chosenGroup(),
            'limits' => $this->formLimitValues(),
            'feature_flags' => $this->formFlagValues(),
        ]);
    }

    /** What the pricing page will show for this plan: every row of its group, the unticked ones struck through. */
    protected function previewLines(): array
    {
        return $this->chosenGroup() === null ? [] : $this->draftPlan()->pricingLines();
    }

    public function save(): void
    {
        $this->authorizeSuperAdmin();

        $editing = $this->editingId ? Plan::withCount('shops')->findOrFail($this->editingId) : null;

        // Shops on a plan keep its group: moving them to another group's plan is the admin move, one shop at a time.
        if ($editing && $editing->shops_count > 0 && ($editing->business_group?->value ?? '') !== $this->businessGroup) {
            $this->addError('businessGroup', 'Shops are on this plan, so its business type can’t change.');

            return;
        }

        $this->validate([
            'businessGroup' => ['required', Rule::enum(BusinessGroup::class)],
            'name' => ['required', 'string', 'max:80'],
            'tagline' => ['nullable', 'string', 'max:160'],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'billingInterval' => ['required', Rule::enum(PlanType::class)],
            'trialDays' => ['required', 'integer', 'min:0', 'max:365'],
            // Only the numbers on the form: one left over from another group isn't shown or saved, so it can't stop the save.
            ...collect($this->countableRows())->mapWithKeys(fn (PlanRow $row, string $key) => ['limits.'.$key => [
                // A row's number is asked for once "Has a usage limit?" is on (a feature can keep a limit while off); an unticked core limit's is ignored.
                ($row->core() === null || $this->ticked($row)) && ($this->limited[$key] ?? false) ? 'required' : 'nullable',
                'integer', 'min:'.$row->minimumLimit(), 'max:100000000',
            ]])->all(),
            'featureFlags.*' => ['boolean'],
        ], [
            'limits.*.required' => 'Enter a limit, or turn off “Has a usage limit?”.',
            'limits.staff_users.min' => 'Allow at least 1 staff user, or untick Staff users for owner login only.',
            'limits.branches.min' => 'Allow at least 2 branches, main included, or untick Branches for the main branch only.',
        ], ['limits.*' => 'limit', 'trialDays' => 'free trial']);

        $data = [
            'business_group' => $this->chosenGroup(),
            'name' => trim($this->name),
            'tagline' => trim($this->tagline) !== '' ? trim($this->tagline) : null,
            'price' => $this->price,
            'billing_interval' => $this->billingInterval,
            'trial_days' => (int) $this->trialDays,
            'is_active' => $this->isActive,
            'is_featured' => $this->isFeatured,
            'limits' => $this->formLimitValues(strict: true),
            'feature_flags' => $this->formFlagValues(),
        ];

        if ($editing) {
            $plan = $editing;
            $plan->update($data);
            app(Entitlements::class)->syncPlan($plan);
            $this->toastSuccess('Plan updated. Shops on this plan now use the new limits, features and tools.');
        } else {
            // features: the old hand-typed pricing lines, no longer shown anywhere.
            Plan::create($data + ['features' => [], 'sort_order' => (int) Plan::forGroup($this->chosenGroup())->max('sort_order') + 1]);
            $this->toastSuccess(! $this->isActive ? 'Plan created, hidden for now. Activate it when the '.$this->chosenGroup()->label().' plans are ready.' : 'Plan created.');
        }

        $this->dispatch('close-modal', name: 'plan-form');
        $this->resetForm();
    }

    public function toggleActive(int $id): void
    {
        $this->authorizeSuperAdmin();

        $plan = Plan::findOrFail($id);
        $firstForGroup = $this->activatesGroup($plan);
        $plan->update(['is_active' => ! $plan->is_active]);

        $this->toastSuccess(match (true) {
            $firstForGroup => 'Plan is now shown. '.$plan->business_group->label().' businesses can now sign up.',
            $plan->is_active => 'Plan is now shown on the pricing page.',
            $plan->business_group !== null && ! Plan::active()->forGroup($plan->business_group)->exists() => 'Plan hidden. '.$plan->business_group->label().' has no active plans left, so its pricing page shows none and nobody of that kind can sign up. Shops already on it are not affected.',
            default => 'Plan hidden from the pricing page. Shops already on it are not affected.',
        });
    }

    /** Whether activating $plan would make it the first active plan of its group, opening signup to that kind of business. */
    public function activatesGroup(Plan $plan): bool
    {
        return $plan->business_group !== null && ! $plan->is_active && ! Plan::active()->forGroup($plan->business_group)->exists();
    }

    public function move(int $id, string $direction): void
    {
        $this->authorizeSuperAdmin();

        // Plans move within their own group's list.
        $group = Plan::findOrFail($id)->business_group;

        DB::transaction(function () use ($id, $direction, $group) {
            $ids = Plan::where('business_group', $group?->value)->ordered()->lockForUpdate()->pluck('id')->all();
            $position = array_search($id, $ids, true);
            $target = $direction === 'up' ? $position - 1 : $position + 1;

            if ($position === false || ! isset($ids[$target])) {
                return;
            }

            [$ids[$position], $ids[$target]] = [$ids[$target], $ids[$position]];

            foreach ($ids as $index => $planId) {
                Plan::whereKey($planId)->update(['sort_order' => $index + 1]);
            }
        });
    }

    public function delete(int $id): void
    {
        $this->authorizeSuperAdmin();

        $plan = Plan::withCount('shops')->findOrFail($id);

        if ($plan->shops_count > 0) {
            $this->toastError($plan->shops_count.' '.str('shop')->plural($plan->shops_count).' '.($plan->shops_count === 1 ? 'is' : 'are').' on this plan. Deactivate it instead — they keep working.');

            return;
        }

        $plan->delete();
        $this->toastSuccess('Plan deleted.');
    }

    public function with(): array
    {
        $plans = Plan::ordered()->withCount('shops')->get();

        // Each group in signup order; a group with no plans isn't listed. (Null: tests' billing fixtures only.)
        $sections = collect([null, ...BusinessGroup::cases()])
            ->map(fn (?BusinessGroup $group) => ['group' => $group, 'plans' => $plans->filter(fn (Plan $plan) => $plan->business_group === $group)->values()])
            ->filter(fn (array $section) => $section['plans']->isNotEmpty())
            ->values();

        return [
            'plans' => $plans,
            'sections' => $sections,
            'formRows' => $this->formRows(),
            'preview' => $this->previewLines(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>Plans</x-ui.page-header>
    </x-slot>

    <x-ui.card title="Plans & pricing" description="Each business type sees its own active plans on the pricing page and at signup, in this order. A business type with no active plans can't sign up. Deactivating a plan hides it there; shops already on it keep working.">
        <x-slot name="actions">
            <x-ui.button size="sm" wire:click="openCreate">New Plan</x-ui.button>
        </x-slot>

        @if ($plans->isEmpty())
            <x-ui.empty-state title="No plans yet" description="Create a plan to show it on the pricing page." />
        @else
            <div class="space-y-6">
            @foreach ($sections as $section)
            <section wire:key="plan-section-{{ $section['group']?->value ?? 'none' }}" data-plan-section="{{ $section['group']?->value ?? 'none' }}">
                <h3 class="mb-2 text-sm font-semibold text-ink">
                    {{ $section['group']?->label() ?? 'No business type' }}
                    <span class="font-normal text-ink-faint">
                        @if ($section['group'] === null)
                            · not shown anywhere
                        @elseif ($section['plans']->contains('is_active', true))
                            · shown to {{ $section['group']->label() }}
                        @else
                            · all hidden, so {{ $section['group']->label() }} can’t sign up yet
                        @endif
                    </span>
                </h3>
            <x-ui.table stack :headers="['Order', 'Plan', 'Price', 'Features', 'Shops', 'Status', '']">
                @foreach ($section['plans'] as $plan)
                    <x-ui.table-row wire:key="plan-{{ $plan->id }}">
                        <x-ui.table-cell primary>
                            <div class="flex gap-1">
                                <button type="button" wire:click="move({{ $plan->id }}, 'up')" @disabled($loop->first) class="rounded p-1 text-ink-faint hover:bg-surface-sunken disabled:opacity-30" aria-label="Move {{ $plan->name }} up">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 15.75 7.5-7.5 7.5 7.5" /></svg>
                                </button>
                                <button type="button" wire:click="move({{ $plan->id }}, 'down')" @disabled($loop->last) class="rounded p-1 text-ink-faint hover:bg-surface-sunken disabled:opacity-30" aria-label="Move {{ $plan->name }} down">
                                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                                </button>
                            </div>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Plan">
                            <div class="flex items-center gap-2 font-medium text-ink">
                                {{ $plan->name }}
                                @if ($plan->is_featured)
                                    <x-ui.badge variant="brand">Most popular</x-ui.badge>
                                @endif
                            </div>
                            @if ($plan->tagline)
                                <p class="text-xs text-ink-faint">{{ $plan->tagline }}</p>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Price" class="font-semibold text-ink">{{ $plan->priceLabel() }} <span class="font-normal text-ink-faint">/ {{ $plan->intervalLabel() }}</span>
                            <span class="block text-xs font-normal text-ink-faint">{{ $plan->trial_days > 0 ? $plan->trial_days.'-day free trial' : 'No free trial' }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Features">
                            @php
                                // A block on purpose: the inline form would pair with a later block close in this file.
                                $lines = array_values(array_filter($plan->pricingLines(), fn (array $line) => $line['key'] !== null));
                            @endphp
                            <details data-plan-lines="{{ $plan->id }}">
                                <summary class="cursor-pointer text-sm">{{ count(array_filter($lines, fn (array $line) => $line['included'])) }} of {{ count($lines) }}</summary>
                                <ul class="mt-2 space-y-1 text-xs">
                                    @foreach ($lines as $line)
                                        <li @class(['text-ink' => $line['included'], 'text-ink-faint line-through' => ! $line['included']])>@unless ($line['included'])<span class="sr-only">Not included: </span>@endunless{{ $line['label'] }}@if ($line['included'] && $line['detail'])<span class="text-ink-faint"> · {{ $line['detail'] }}</span>@endif</li>
                                    @endforeach
                                </ul>
                            </details>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Shops">{{ $plan->shops_count }}</x-ui.table-cell>
                        <x-ui.table-cell label="Status">
                            <x-ui.badge :variant="$plan->is_active ? 'success' : 'neutral'">{{ $plan->is_active ? 'Active' : 'Inactive' }}</x-ui.badge>
                        </x-ui.table-cell>
                        <x-ui.table-cell actions>
                            <x-ui.row-actions label="Actions for {{ $plan->name }}">
                                <x-ui.menu-item wire:click="openEdit({{ $plan->id }})">Edit</x-ui.menu-item>
                                @if ($this->activatesGroup($plan))
                                    <x-ui.menu-item wire:click="toggleActive({{ $plan->id }})" confirm="This is the first {{ $plan->business_group->label() }} plan to go live. From now on {{ $plan->business_group->label() }} businesses can sign up, choosing from their active plans on the pricing page. Shops already on a plan are not affected." confirm-label="Activate">Activate</x-ui.menu-item>
                                @else
                                    <x-ui.menu-item wire:click="toggleActive({{ $plan->id }})">{{ $plan->is_active ? 'Deactivate' : 'Activate' }}</x-ui.menu-item>
                                @endif
                                <x-ui.menu-divider />
                                <x-ui.menu-item danger wire:click="delete({{ $plan->id }})" confirm="Delete the {{ $plan->name }} plan permanently?" confirm-label="Delete">Delete</x-ui.menu-item>
                            </x-ui.row-actions>
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
            </section>
            @endforeach
            </div>
        @endif
    </x-ui.card>

    <x-ui.modal name="plan-form" max-width="xl">
        <form wire:submit="save" class="p-6">
            <h2 class="text-lg font-semibold text-ink">{{ $editingId ? 'Edit Plan' : 'New Plan' }}</h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Sold to" name="businessGroup" for="planBusinessGroup" :help="$groupLocked ? 'Shops are on this plan, so its business type is fixed. Move shops to another business type’s plan from their shop page.' : 'The kind of business this plan is for. It lists only the features that kind of business uses.'">
                    @if ($groupLocked)
                        <p id="planBusinessGroup" class="py-2.5 text-sm font-medium text-ink" data-group-locked>{{ BusinessGroup::tryFrom($businessGroup)?->label() ?? 'No business type' }}</p>
                    @else
                        <div wire:key="plan-group-{{ $formVersion }}">
                            <x-ui.select wire:model.live="businessGroup" id="planBusinessGroup">
                                <option value="">Choose a business type</option>
                                @foreach (BusinessGroup::cases() as $group)
                                    <option value="{{ $group->value }}">{{ $group->label() }}</option>
                                @endforeach
                            </x-ui.select>
                        </div>
                    @endif
                </x-ui.field>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-ui.field label="Name" name="name" for="planName">
                        <x-ui.input wire:model="name" id="planName" maxlength="80" />
                    </x-ui.field>
                    <x-ui.field label="Tagline" name="tagline" for="planTagline" help="One short line under the name">
                        <x-ui.input wire:model="tagline" id="planTagline" maxlength="160" />
                    </x-ui.field>
                    <x-ui.field label="Price (Rs)" name="price" for="planPrice">
                        <x-ui.input wire:model="price" id="planPrice" type="number" min="0" step="0.01" />
                    </x-ui.field>
                    <x-ui.field label="Billed" name="billingInterval" for="planInterval">
                        <div wire:key="plan-interval-{{ $formVersion }}">
                            <x-ui.select wire:model="billingInterval" id="planInterval">
                                @foreach (PlanType::cases() as $interval)
                                    <option value="{{ $interval->value }}">{{ $interval->label() }}</option>
                                @endforeach
                            </x-ui.select>
                        </div>
                    </x-ui.field>
                    <x-ui.field label="Free trial (days)" name="trialDays" for="planTrialDays" help="Full use of the plan from signup, before the first payment. 0 asks for payment straight away. Changing it affects new signups only.">
                        <x-ui.input wire:model="trialDays" id="planTrialDays" type="number" min="0" max="365" />
                    </x-ui.field>
                </div>

                <div class="flex flex-wrap gap-6">
                    <x-ui.checkbox wire:model="isActive" label="Show on pricing page" />
                    <x-ui.checkbox wire:model="isFeatured" label="Highlight as “Most popular”" />
                </div>

                <div class="rounded-lg border border-line p-4">
                    <p class="text-sm font-medium text-ink-muted">Features &amp; tools</p>
                    <p class="text-xs text-ink-faint">Everything this kind of business can use, and nothing it can’t. Ticked rows are on for every shop on the plan; an unticked one stays on the pricing page, struck through. Give a row a usage limit if you like: none is unlimited. You can still change a single shop from its page.</p>
                    @if ($formRows === [])
                        <p class="mt-3 text-sm text-ink-faint" data-rows-waiting>Choose who the plan is sold to first.</p>
                    @endif
                    <div class="mt-3 divide-y divide-line" data-plan-rows>
                        @foreach ($formRows as $row)
                            @php
                                $storage = $row->countable() ? $row->limitStorageKey() : null;
                                $fieldId = 'limit-'.str_replace(':', '-', (string) $storage);
                            @endphp
                            <div class="py-2.5" wire:key="plan-row-{{ $businessGroup }}-{{ $row->key }}" data-plan-row="{{ $row->key }}">
                                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                    @if ($row->alwaysIncluded())
                                        <label class="flex items-center gap-2.5 text-sm text-ink-muted" data-always-included>
                                            <input type="checkbox" checked disabled class="h-4 w-4 rounded border-line-strong bg-surface text-primary opacity-60">
                                            {{ $row->displayLabel() }}
                                        </label>
                                    @else
                                        <x-ui.checkbox wire:model.live="featureFlags.{{ $row->key }}" :label="$row->displayLabel()" />
                                    @endif
                                    @if ($row->core() !== null && ! $row->alwaysIncluded() && ! ($featureFlags[$row->key] ?? false))
                                        <span class="text-xs text-ink-faint">{{ $row->core() === LimitKey::StaffUsers ? 'Owner login only' : 'Main branch only' }}</span>
                                    @elseif ($storage)
                                        <div class="flex flex-wrap items-center gap-3">
                                            <x-ui.checkbox wire:model.live="limited.{{ $storage }}" label="Has a usage limit?" />
                                            @if ($limited[$storage] ?? false)
                                                <div class="flex items-center gap-2">
                                                    <x-ui.input wire:model.live.debounce.400ms="limits.{{ $storage }}" id="{{ $fieldId }}" type="number" min="{{ $row->minimumLimit() }}" class="w-28" aria-label="{{ $row->label }} limit" />
                                                    <span class="text-xs text-ink-faint">{{ \Illuminate\Support\Str::after((string) $row->amountLabel(2), '2 ') }}</span>
                                                </div>
                                            @else
                                                <span class="text-xs text-ink-faint">Unlimited</span>
                                            @endif
                                        </div>
                                    @endif
                                </div>
                                @if ($row->core() === LimitKey::SalesPerMonth)
                                    <p class="mt-1 text-xs text-ink-faint">Sales are never blocked: shops over the limit are only flagged.</p>
                                @elseif ($row->core() === LimitKey::Branches)
                                    <p class="mt-1 text-xs text-ink-faint">The main branch counts as one.</p>
                                @endif
                                @if ($storage)
                                    <x-ui.error :messages="$errors->get('limits.'.$storage)" class="mt-1" />
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="rounded-lg border border-line bg-surface-sunken/60 p-4">
                    <p class="text-sm font-medium text-ink-muted">Pricing page preview</p>
                    <p class="text-xs text-ink-faint">Built from the rows above, so there's nothing else to keep in sync.</p>
                    <ul class="mt-3 space-y-2 text-sm" data-plan-preview>
                        @foreach ($preview as $line)
                            <li @class(['flex gap-2.5', 'text-ink-faint' => ! $line['included'], 'text-ink' => $line['included']])>
                                @if ($line['included'])
                                    <svg class="mt-0.5 h-4 w-4 shrink-0 text-success" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 12.75 6 6 9-13.5" /></svg>
                                    <span>{{ $line['label'] }}@if ($line['detail'])<span class="text-ink-faint"> · {{ $line['detail'] }}</span>@endif</span>
                                @else
                                    <svg class="mt-0.5 h-4 w-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                                    <span class="line-through"><span class="sr-only">Not included: </span>{{ $line['label'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button variant="secondary" x-on:click="$dispatch('close-modal', { name: 'plan-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">{{ $editingId ? 'Save Plan' : 'Create Plan' }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
