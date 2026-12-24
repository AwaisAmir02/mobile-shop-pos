<?php

use App\Enums\BusinessCategory;
use App\Enums\FeatureKey;
use App\Enums\LimitKey;
use App\Enums\PlanType;
use App\Enums\ShopModule;
use App\Enums\TypeModule;
use App\Enums\SubscriptionStatus;
use App\Livewire\Concerns\ManagesShopStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Plan;
use App\Models\PlanMove;
use App\Models\Shop;
use App\Models\UdhaarTransaction;
use App\Services\Billing\BillingCycle;
use App\Services\Billing\Entitlements;
use App\Services\Billing\PlanMoveService;
use App\Services\BusinessCategories;
use App\Services\LeftoverCategories;
use App\Services\ShopReportService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] #[Title('Shop Details')] class extends Component
{
    use ManagesShopStatus;
    use Toasts;

    public Shop $shop;

    public string $name = '';
    public string $phone = '';
    public string $email = '';
    public string $address = '';
    public string $businessCategory = '';

    /** @var list<string> related trades also run (BusinessCategory::combinesWith) */
    public array $businessAddons = [];

    public string $planId = '';
    public string $planType = 'monthly';
    public string $subscriptionStatus = 'inactive';
    public string $subscriptionStartDate = '';
    public bool $autoBilling = false;
    public string $extendDays = '7';
    /** @var array<string, string> per LimitKey value; blank = use the plan's limit */
    public array $limitOverrides = [];
    /** blank = the plan's listed price; a number replaces it on this shop's plan invoices */
    public string $customPlanPrice = '';

    /** The admin move (pricing redesign S5): the plan picked, the suggestion to start with. */
    public string $movePlanId = '';
    /** Ticked: renewals stay at what the shop pays now (custom_plan_price). */
    public bool $keepPrice = true;

    public string $newPassword = '';
    public string $newPassword_confirmation = '';

    public string $periodType = 'day';
    public string $day = '';
    public string $month = '';

    public function mount(Shop $shop): void
    {
        $this->shop = $shop;

        $this->name = $shop->name;
        $this->phone = (string) $shop->phone;
        $this->email = (string) $shop->email;
        $this->address = (string) $shop->address;
        $this->businessCategory = $shop->business_category?->value ?? '';
        $this->businessAddons = array_map(fn (BusinessCategory $c) => $c->value, $shop->businessAddons());

        $this->planId = $shop->plan_id !== null ? (string) $shop->plan_id : '';
        $this->planType = $shop->plan_type?->value ?? 'monthly';
        $this->subscriptionStatus = $shop->subscription_status->value;
        $this->subscriptionStartDate = $shop->subscription_start_date?->toDateString() ?? now()->toDateString();
        $this->autoBilling = (bool) $shop->auto_billing;
        $this->customPlanPrice = $shop->custom_plan_price !== null ? (string) (float) $shop->custom_plan_price : '';
        $overrides = $shop->limit_overrides ?? [];
        foreach (LimitKey::cases() as $key) {
            $legacy = $key->legacyColumn();
            $this->limitOverrides[$key->value] = (string) ($overrides[$key->value] ?? ($legacy ? $shop->{$legacy} : null) ?? '');
        }

        $this->movePlanId = (string) (app(PlanMoveService::class)->suggest($shop)?->id ?? '');

        $this->day = now()->toDateString();
        $this->month = now()->format('Y-m');
    }

    /**
     * Moves this one shop to the picked plan (PlanMoveService): features and
     * limits now, no invoice, the period carries on, the price from the next
     * renewal. Confirmed in the browser first, naming the shop and both plans.
     */
    public function moveShop(PlanMoveService $moves): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);

        $this->validate(['movePlanId' => ['required', Rule::exists('plans', 'id')]], ['movePlanId.required' => 'Choose the plan to move this shop to.'], ['movePlanId' => 'plan']);

        try {
            $move = $moves->move($this->shop, Plan::findOrFail((int) $this->movePlanId), $this->keepPrice, auth()->user());
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        // The Subscription form above must show (and save) the new plan, not the old one.
        $this->shop->refresh();
        $this->planId = (string) $this->shop->plan_id;
        $this->customPlanPrice = $this->shop->custom_plan_price !== null ? (string) (float) $this->shop->custom_plan_price : '';
        $this->movePlanId = (string) ($moves->suggest($this->shop)?->id ?? '');
        $this->keepPrice = true;

        $this->toastSuccess($this->shop->name.' moved to '.$move->to_plan_name.'. No invoice was made; it pays Rs '.number_format((float) $move->new_price, 2).' from its next renewal.');
    }

    public function saveInfo(): void
    {
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'businessCategory' => ['nullable', Rule::enum(BusinessCategory::class)],
        ]);

        $previousType = $this->shop->business_category?->value;

        $this->shop->update([
            'name' => $this->name,
            'phone' => $this->phone !== '' ? $this->phone : null,
            'email' => $this->email !== '' ? $this->email : null,
            'address' => $this->address !== '' ? $this->address : null,
            'business_category' => $this->businessCategory !== '' ? $this->businessCategory : null,
            'business_addons' => ($addons = BusinessCategory::tryFrom($this->businessCategory)?->cleanAddons($this->businessAddons) ?? []) !== [] ? $addons : null,
        ]);

        $this->shop->refresh();

        // Its screens, roles and words follow the new type by themselves (TypeProfile). Its starter records are
        // added here, and a mobile shop's unused categories go; anything in use stays.
        if ($this->shop->business_category?->value !== $previousType) {
            app(BusinessCategories::class)->applyDefaults($this->shop);
            app(LeftoverCategories::class)->tidy($this->shop);
            $this->shop->refresh();
        }

        // Pricing redesign D7: a new kind of business never changes the plan; it's flagged for the move tool.
        $this->toastSuccess($this->shop->planFitsBusiness()
            ? 'Shop information updated.'
            : 'Shop information updated. Its plan, '.$this->shop->plan->adminName().', is sold to another kind of business. Nothing about its billing changed; see Subscription & Billing to move it.');
    }

    public function updatedPlanId(): void
    {
        $plan = $this->planId !== '' ? Plan::find($this->planId) : null;

        if ($plan) {
            $this->planType = $plan->billing_interval->value;
        }
    }

    public function saveSubscription(): void
    {
        $this->validate([
            'planId' => ['nullable', Rule::exists('plans', 'id'), function ($attribute, $value, $fail) {
                // A shop with no plan gets one of its own kind of business's plans here; a shop already on a
                // plan changes with the move tool (moveShop), which keeps the price and checks open invoices.
                // (A plan with no group exists only in tests' billing fixtures.)
                $plan = Plan::find($value);

                if ($plan && $plan->id !== $this->shop->plan_id && $plan->business_group !== null) {
                    if ($this->shop->plan_id !== null) {
                        $fail('A shop already on a plan changes plan with “Move to another plan” below, which keeps the shop’s price and checks open invoices first.');
                    } elseif ($plan->business_group !== $this->shop->businessGroup()) {
                        $fail($plan->adminName().' is sold to another kind of business.');
                    }
                }
            }],
            'planType' => ['required', Rule::enum(PlanType::class)],
            'subscriptionStatus' => ['required', Rule::enum(SubscriptionStatus::class)],
            'subscriptionStartDate' => ['required', 'date'],
            'customPlanPrice' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            ...collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $key) => ['limitOverrides.'.$key->value => ['nullable', 'integer', 'min:'.$key->minimum()]])->all(),
        ], [], ['customPlanPrice' => 'custom price', ...collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $key) => ['limitOverrides.'.$key->value => $key->label()])->all()]);

        $values = collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $key) => [$key->value => (string) ($this->limitOverrides[$key->value] ?? '')]);
        // Plan rows' own numbers (PlanCounters) are kept, as set on the Plan rows card.
        $rowOverrides = array_diff_key($this->shop->limit_overrides ?? [], array_flip(array_column(LimitKey::cases(), 'value')));
        $limitOverrides = [...$rowOverrides, ...$values->reject(fn (string $value) => $value === '')->map(fn (string $value) => (int) $value)->all()];

        $customPrice = $this->customPlanPrice !== '' ? round((float) $this->customPlanPrice, 2) : null;
        $priceChanged = $customPrice !== ($this->shop->custom_plan_price !== null ? round((float) $this->shop->custom_plan_price, 2) : null);

        $this->shop->update([
            'limit_overrides' => $limitOverrides === [] ? null : $limitOverrides,
            'custom_plan_price' => $customPrice,
            'plan_id' => $this->planId !== '' ? (int) $this->planId : null,
            'plan_type' => $this->planType,
            'subscription_status' => $this->subscriptionStatus,
            'subscription_start_date' => $this->subscriptionStartDate,
            'auto_billing' => $this->autoBilling,
            ...collect(LimitKey::cases())->filter(fn (LimitKey $key) => $key->legacyColumn() !== null)
                ->mapWithKeys(fn (LimitKey $key) => [$key->legacyColumn() => $values[$key->value] !== '' ? $values[$key->value] : null])->all(),
        ]);

        $this->shop->refresh();
        app(Entitlements::class)->syncFeatureFlags($this->shop);
        app(Entitlements::class)->forgetMeters($this->shop);
        $this->shop->refresh();

        // The invoice already waiting for payment takes the new price too, not just the next one.
        $repriced = null;

        if ($priceChanged) {
            try {
                $repriced = app(BillingCycle::class)->repriceOpenInvoice($this->shop);
            } catch (\RuntimeException $e) {
                $this->toastError('Subscription updated. '.$e->getMessage());

                return;
            }
        }

        $this->toastSuccess($repriced
            ? 'Subscription updated. Invoice '.$repriced->invoice_number.' is now Rs '.number_format((float) $repriced->total, 2).'.'
            : 'Subscription updated.');

        if ($repriced) {
            $this->dispatch('billing-records-changed');
        }
    }

    /** More free days for a shop still on (or just past) its trial. */
    public function extendTrial(BillingCycle $cycle): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);

        $this->validate(['extendDays' => ['required', 'integer', 'min:1', 'max:365']], [], ['extendDays' => 'days']);

        try {
            $this->shop = $cycle->extendTrial($this->shop, (int) $this->extendDays);
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toastSuccess('Trial extended to '.$this->shop->trial_ends_at->format('d M Y, g:i a').'.');
    }

    public function renewSubscription(BillingCycle $cycle): void
    {
        // On a trial the first payment starts the paid period; renewing here would skip it and leave the signup invoice open.
        if ($cycle->onTrial($this->shop)) {
            $this->toastError('This shop is on its free trial. Its paid period starts when the first payment is confirmed.');

            return;
        }

        $this->shop->update([
            'subscription_start_date' => now()->toDateString(),
            'subscription_status' => SubscriptionStatus::Active->value,
        ]);

        $this->shop->refresh();
        $this->subscriptionStartDate = $this->shop->subscription_start_date->toDateString();
        $this->subscriptionStatus = $this->shop->subscription_status->value;

        $this->toastSuccess('Subscription renewed.');
    }

    public function resetPassword(): void
    {
        $this->validate([
            'newPassword' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $this->shop->user;

        abort_if(! $user, 404);

        $user->update(['password' => Hash::make($this->newPassword)]);

        $this->reset(['newPassword', 'newPassword_confirmation']);
        $this->toastSuccess("Password reset for {$user->loginLabel()}.");
    }

    public function setPeriodType(string $type): void
    {
        $this->periodType = $type;
    }

    public function toggleUserActive(int $userId): void
    {
        $user = $this->shop->users()->findOrFail($userId);

        $user->update(['is_active' => ! $user->is_active]);

        $this->toastSuccess($user->is_active ? "{$user->name} activated." : "{$user->name} deactivated.");
    }

    public function moduleOn(ShopModule $module): bool
    {
        return ! $this->shop->isScreenDisabled($module->mainScreen())
            && ($module->feature() === null || (bool) $this->shop->{$module->feature()->column()});
    }

    /** Whether the features this module depends on let anyone reach it; its own switch is moduleOn(). */
    public function moduleAvailable(ShopModule $module): bool
    {
        if (! $module->offeredTo($this->shop)) {
            return false;
        }

        if ($this->planBlocks($module)) {
            return false;
        }

        // An online seller always has Daraz to connect there.
        if ($module === ShopModule::SettingsIntegrations && $this->shop->usesTool(\App\Enums\OnlineTool::Marketplace)) {
            return true;
        }

        $needs = $module->needsAnyOf();

        return $needs === [] || collect($needs)->contains(fn (FeatureKey $feature) => (bool) $this->shop->{$feature->column()});
    }

    /**
     * The one switch for a module and everything in it. A module backed by a
     * feature is switched by that feature (following the plan unless it is
     * overridden here); any other is switched with disabled_screens. Either
     * way the module's own entries are cleared first, so a leftover from the
     * old per-screen switches can't keep part of it off.
     */
    public function toggleModule(string $module): void
    {
        $module = ShopModule::from($module);
        abort_unless($module->offeredTo($this->shop), 404);

        if (! $this->moduleAvailable($module)) {
            $this->toastError($module->label().': '.lcfirst((string) $this->moduleNeeds($module)).($this->planBlocks($module) ? '.' : ' first.'));

            return;
        }

        $turnOn = ! $this->moduleOn($module);

        $disabled = array_values(array_diff($this->shop->disabled_screens ?? [], $module->screenValues()));

        if (! $turnOn && $module->feature() === null) {
            $disabled[] = $module->value;
        }

        $this->shop->update(['disabled_screens' => $disabled]);

        if ($module->feature() !== null && (bool) $this->shop->{$module->feature()->column()} !== $turnOn) {
            $this->setFeature($module->feature(), $turnOn);
        }

        $this->shop->refresh();

        $this->toastSuccess($module->label().($turnOn ? ' turned on' : ' turned off').' for this shop.');
    }

    /**
     * A shop feature switch (shops.{feature}_enabled). Nothing in the shop's
     * own UI can flip them, only this page. Features with screens of their
     * own are switched through their module row (toggleModule).
     */
    public function toggleFeature(string $feature): void
    {
        $feature = FeatureKey::from($feature);
        abort_unless($this->shop->listsFeature($feature), 404);
        $this->setFeature($feature, ! $this->shop->{$feature->column()});
        $this->shop->refresh();

        $this->toastSuccess($feature->adminSwitch()['toast'].($this->shop->{$feature->column()} ? ' enabled' : ' disabled').' for this shop.');
    }

    public function applyCategoryDefaults(BusinessCategories $categories): void
    {
        if (! $this->shop->business_category) {
            $this->toastError('Choose and save a business category first.');

            return;
        }

        $categories->applyDefaults($this->shop);
        $kept = app(LeftoverCategories::class)->tidy($this->shop)['kept'];
        $this->shop->refresh();

        $this->toastSuccess('Starter records for '.$this->shop->business_category->label().' added.'.($kept === [] ? '' : ' Still in use, so kept: '.implode(', ', array_keys($kept)).'.'));
    }

    protected function setFeature(FeatureKey $feature, bool $value): void
    {
        $entitlements = app(Entitlements::class);

        if ($feature->planControlled() && $entitlements->governed($this->shop)) {
            $entitlements->setFeatureOverride($this->shop, $feature, $value);
        } else {
            $this->shop->update([$feature->column() => $value]);
        }
    }

    /** A Retail counter module the shop's plan leaves out: it's switched on the Plan rows card instead. */
    public function planBlocks(ShopModule $module): bool
    {
        return in_array($module, \App\Support\PlanCatalogue::RETAIL_MODULES, true)
            && ! $this->shop->planAllowsRow(\App\Support\PlanCatalogue::moduleKey($module));
    }

    public function moduleNeeds(ShopModule $module): ?string
    {
        return $this->planBlocks($module) ? 'Not in its plan: turn it on for this shop under Plan rows' : $module->needsLabel();
    }

    /** HisabOKitab's switch for one tool or module row of the shop's plan: 'plan', 'on' or 'off'. */
    public function setRowOverride(string $key, string $value): void
    {
        $row = $this->shop->plan?->business_group ? \App\Support\PlanCatalogue::row($this->shop->plan->business_group, $key) : null;
        abort_if($row === null || $row->feature() !== null || ! in_array($value, ['plan', 'on', 'off'], true), 404);

        app(Entitlements::class)->setRowOverride($this->shop, $key, $value === 'plan' ? null : $value === 'on');
        $this->shop->refresh();

        $this->toastSuccess($row->label.($value === 'plan' ? ' now follows the plan.' : ' is now '.$value.' for this shop.'));
    }

    /** HisabOKitab's own number for one countable row of the shop's plan; blank follows the plan. */
    public function setRowLimit(string $key, string $value): void
    {
        $row = $this->shop->plan?->business_group ? \App\Support\PlanCatalogue::row($this->shop->plan->business_group, $key) : null;
        abort_if($row === null || $row->limitKey !== null || ! $row->countable(), 404);

        $value = trim($value);

        if ($value !== '' && (! ctype_digit($value) || (int) $value > 100000000)) {
            $this->toastError('Enter a whole number, or leave it blank to follow the plan.');

            return;
        }

        $overrides = $this->shop->limit_overrides ?? [];

        if ($value === '') {
            unset($overrides[$key]);
        } else {
            $overrides[$key] = (int) $value;
        }

        $this->shop->update(['limit_overrides' => $overrides === [] ? null : $overrides]);
        app(Entitlements::class)->forgetMeters($this->shop);
        $this->toastSuccess($value === '' ? $row->label.' now follows the plan’s limit.' : $row->label.' is limited to '.$row->amountLabel((int) $value).' for this shop.');
    }

    public function usePlanDefault(string $feature): void
    {
        app(Entitlements::class)->setFeatureOverride($this->shop, FeatureKey::from($feature), null);
        $this->shop->refresh();

        $this->toastSuccess(FeatureKey::from($feature)->label().' now follows the plan.');
    }

    protected function periodRange(): array
    {
        if ($this->periodType === 'month') {
            $start = Carbon::createFromFormat('Y-m', $this->month)->startOfMonth();
            $end = $start->copy()->endOfMonth();
        } else {
            $start = Carbon::parse($this->day)->startOfDay();
            $end = Carbon::parse($this->day)->endOfDay();
        }

        return [$start, $end];
    }

    protected function periodLabel(): string
    {
        [$start] = $this->periodRange();

        return $this->periodType === 'month' ? $start->format('F Y') : $start->format('d M Y');
    }

    public function with(ShopReportService $reports, PlanMoveService $moves): array
    {
        [$start, $end] = $this->periodRange();
        $moveCandidates = $moves->candidates($this->shop);
        $movePlan = $moveCandidates->firstWhere('id', (int) $this->movePlanId);

        $udhaarBalances = UdhaarTransaction::where('shop_id', $this->shop->id)
            ->selectRaw("SUM(
                CASE type
                    WHEN 'given' THEN amount
                    WHEN 'repayment_reversal' THEN amount
                    WHEN 'repayment' THEN -amount
                    WHEN 'given_reversal' THEN -amount
                    ELSE 0
                END
            ) as balance")
            ->value('balance');

        return [
            'periodLabel' => $this->periodLabel(),
            'productCount' => $this->shop->products()->count(),
            'customerCount' => $this->shop->customers()->count(),
            'udhaarOutstanding' => max(0.0, (float) $udhaarBalances),
            'loginEmail' => $this->shop->user?->loginLabel(),
            'nextChargeDate' => app(BillingCycle::class)->nextChargeDate($this->shop),
            'onTrial' => app(BillingCycle::class)->onTrial($this->shop),
            'backupStale' => \App\Models\BackupRun::isStale(),
            'phase' => app(BillingCycle::class)->phase($this->shop),
            'cycleEndsAt' => app(BillingCycle::class)->endsAt($this->shop),
            'cycleDaysLeft' => app(BillingCycle::class)->daysLeft($this->shop),
            'locked' => app(BillingCycle::class)->locked($this->shop),
            // The current plan whatever it is (even another group's: D7); with no plan yet, its own kind of
            // business's plans. Moving a shop already on a plan is the move tool's job.
            'plans' => Plan::ordered()->get()
                ->filter(fn (Plan $plan) => $plan->id === $this->shop->plan_id
                    || ($this->shop->plan_id === null && $plan->business_group !== null && $plan->business_group === $this->shop->businessGroup()))
                ->values(),
            'governed' => app(Entitlements::class)->governed($this->shop),
            'moveCandidates' => $moveCandidates,
            'moveSuggestion' => $moves->suggest($this->shop),
            'moveReason' => $moves->reason($this->shop),
            'movePlan' => $movePlan,
            'moveComparison' => $movePlan ? $moves->comparison($this->shop, $movePlan) : null,
            'moveRefusal' => $movePlan ? $moves->refusal($this->shop, $movePlan) : null,
            'recentMoves' => PlanMove::where('shop_id', $this->shop->id)->with('movedBy')->latest('id')->limit(5)->get(),
            'hiddenModules' => array_values(array_filter($this->shop->switchableModules(), fn (TypeModule $module) => ! $this->shop->showsModule($module))),
            'planLimits' => $this->shop->plan?->limits ?? [],
            'limitsInUse' => collect(LimitKey::cases())->mapWithKeys(fn (LimitKey $key) => [$key->value => app(Entitlements::class)->limitInUse($this->shop, $key)])->all(),
            'meters' => app(Entitlements::class)->meters($this->shop, fresh: true),
            'shopAddons' => $this->shop->addons()->latest('id')->limit(10)->get(),
            // The plan's tool and module rows (features have their own switches above), as this shop has them.
            'planRows' => array_values(array_filter(app(Entitlements::class)->rows($this->shop), fn (array $state) => $state['row']->feature() === null)),
            'featureOverrides' => collect(FeatureKey::cases())
                ->filter(fn (FeatureKey $feature) => app(Entitlements::class)->featureOverride($this->shop, $feature) !== null)
                ->map(fn (FeatureKey $feature) => [
                    'key' => $feature->value,
                    'label' => $feature->label(),
                    'value' => app(Entitlements::class)->featureOverride($this->shop, $feature),
                    'plan' => app(Entitlements::class)->planFeature($this->shop, $feature),
                ])->values(),
            'users' => $this->shop->users()->with('role')->orderByDesc('is_owner')->orderBy('name')->get(),
            'groupedModules' => ShopModule::grouped($this->shop),
            // Only what its group's plans can include (or is on anyway, to turn off): never another group's.
            'otherFeatures' => collect(FeatureKey::adminSwitches())
                ->filter(fn (FeatureKey $feature) => ShopModule::forFeature($feature) === null && $this->shop->listsFeature($feature))
                ->values()->all(),
            ...$reports->summary($this->shop, $start, $end),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('admin.dashboard') }}" back-label="Shops">
            {{ $shop->name }}
            @if ($shop->status() !== \App\Enums\ShopStatus::Active)
                <x-ui.badge :variant="$shop->status()->badge()" class="ml-2 align-middle" data-shop-status>{{ $shop->status()->label() }}</x-ui.badge>
            @endif
            <x-slot name="actions">
                <x-ui.button variant="secondary" size="sm" href="{{ route('admin.support', ['shop' => $shop->id, 'status' => 'all']) }}" wire:navigate>Support tickets</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    {{-- Sections as tabs. Every panel is rendered as before (same forms and
         actions); only the visible one shows, so nothing typed is lost when
         switching. The tab is kept in the URL hash, so reloads and Livewire
         updates stay on it. --}}
    <div
        x-data="{
            tabs: ['overview', 'billing', 'activity', 'access'],
            tab: 'overview',
            init() {
                const hash = location.hash.slice(1);
                if (this.tabs.includes(hash)) this.tab = hash;
            },
            show(name) {
                this.tab = name;
                history.replaceState(null, '', '#' + name);
            },
            step(by) {
                const next = this.tabs[(this.tabs.indexOf(this.tab) + by + this.tabs.length) % this.tabs.length];
                this.show(next);
                this.$nextTick(() => document.getElementById('shop-tab-' + next).focus());
            },
        }"
        data-shop-tabs
    >
        <div class="-mt-2 mb-6 flex gap-1 overflow-x-auto border-b border-line" role="tablist" aria-label="Shop sections">
            {{-- Short labels on phones so all four fit without scrolling. --}}
            @foreach (['overview' => ['Overview', 'Overview'], 'billing' => ['Subscription & Billing', 'Billing'], 'activity' => ['Activity', 'Activity'], 'access' => ['Team & Access', 'Team']] as $key => [$tabLabel, $shortLabel])
                <button
                    type="button"
                    role="tab"
                    id="shop-tab-{{ $key }}"
                    aria-controls="shop-panel-{{ $key }}"
                    :aria-selected="(tab === '{{ $key }}').toString()"
                    :tabindex="tab === '{{ $key }}' ? 0 : -1"
                    x-on:click="show('{{ $key }}')"
                    x-on:keydown.arrow-right.prevent="step(1)"
                    x-on:keydown.arrow-left.prevent="step(-1)"
                    class="relative shrink-0 whitespace-nowrap px-3.5 pb-3 pt-2 text-sm font-semibold transition-colors focus-visible:rounded-lg"
                    :class="tab === '{{ $key }}' ? 'text-on-primary-soft after:absolute after:inset-x-2 after:-bottom-px after:h-0.5 after:rounded-full after:bg-primary' : 'text-ink-faint hover:text-ink'"
                >@if ($shortLabel !== $tabLabel)<span class="hidden sm:inline">{{ $tabLabel }}</span><span class="sm:hidden">{{ $shortLabel }}</span>@else{{ $tabLabel }}@endif</button>
            @endforeach
        </div>
        <div id="shop-panel-overview" role="tabpanel" aria-labelledby="shop-tab-overview" tabindex="0" x-show="tab === 'overview'" x-cloak>
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <div class="lg:col-span-2">
                    <x-ui.card title="Shop Information">
                        <form wire:submit="saveInfo" class="space-y-4">
                            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <x-ui.field label="Shop Name" name="name" for="name" class="sm:col-span-2">
                                    <x-ui.input wire:model="name" id="name" />
                                </x-ui.field>

                                <x-ui.field label="Phone" name="phone" for="phone">
                                    <x-ui.input wire:model="phone" id="phone" type="tel" />
                                </x-ui.field>

                                <x-ui.field label="Email" name="email" for="email">
                                    <x-ui.input wire:model="email" id="email" type="email" />
                                </x-ui.field>

                                <x-ui.field label="Address" name="address" for="address" class="sm:col-span-2">
                                    <x-ui.input wire:model="address" id="address" />
                                </x-ui.field>

                                <x-ui.field label="Business category" name="businessCategory" for="businessCategory" class="sm:col-span-2" help="Its menu, roles and wording follow at once, and its starter categories are added. A screen or category with records in it stays. Its plan doesn’t change.">
                                    <x-ui.select wire:model="businessCategory" id="businessCategory">
                                        <option value="">Not set — treated as a mobile shop</option>
                                        @foreach (BusinessCategory::cases() as $option)
                                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                        @endforeach
                                    </x-ui.select>
                                </x-ui.field>
@if (($partners = BusinessCategory::tryFrom($businessCategory)?->combinesWith() ?? []) !== [])
                                <div class="sm:col-span-2" data-business-addons>
                                    <p class="text-sm font-medium text-ink">Also runs</p>
                                    <div class="mt-1 flex flex-wrap gap-3">
                                        @foreach ($partners as $partner)
                                            <x-ui.checkbox wire:model="businessAddons" :value="$partner->value" :label="$partner->label()" />
                                        @endforeach
                                    </div>
                                </div>
@endif
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-surface-sunken px-3 py-2 text-xs text-ink-muted">
                                <span>
                                    Switched off by the owner:
                                    <span class="font-medium text-ink">{{ $hiddenModules === [] ? 'nothing' : collect($hiddenModules)->map->label()->implode(', ') }}</span>
                                </span>
                                @if ($shop->business_category)
                                    <button type="button" wire:click="applyCategoryDefaults" wire:confirm="Add the {{ $shop->business_category->label() }} starter records this shop is missing (product categories and the like)? A mobile shop's categories go if nothing uses them. Nothing else is deleted." class="font-semibold text-link hover:underline">Add missing starter records</button>
                                @endif
                            </div>

                            <div class="flex justify-end">
                                <x-ui.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveInfo">
                                    Save Info
                                </x-ui.button>
                            </div>
                        </form>
                    </x-ui.card>
                </div>

                <div class="space-y-6">
                <x-ui.stat label="Subscription Status" :value="$phase === \App\Enums\BillingPhase::Manual ? ($shop->isSubscriptionActive() ? 'Active' : 'Inactive') : $phase->label()" :sub="$phase === \App\Enums\BillingPhase::Manual ? null : ($locked ? 'Locked — the shop can log in but every screen asks for payment' : 'Automatic billing')" />
                <x-ui.stat label="Product Count" :value="$productCount" />
                <x-ui.stat label="Customer Count" :value="$customerCount" />
                <x-ui.stat label="Udhaar Outstanding" value="Rs {{ number_format($udhaarOutstanding, 2) }}" sub="Current, across all customers" />
                <x-ui.stat label="Login" :value="$loginEmail ?? 'N/A'" />

                <x-ui.card title="Reset Login Password" description="Sets a new password without needing the current one.">
                    <form wire:submit="resetPassword" class="space-y-4">
                        <x-ui.field label="New Password" name="newPassword" for="newPassword">
                            <x-ui.input wire:model="newPassword" id="newPassword" type="password" autocomplete="new-password" />
                        </x-ui.field>

                        <x-ui.field label="Confirm Password" name="newPassword_confirmation" for="newPassword_confirmation">
                            <x-ui.input wire:model="newPassword_confirmation" id="newPassword_confirmation" type="password" autocomplete="new-password" />
                        </x-ui.field>

                        <div class="flex justify-end">
                            <x-ui.button type="submit" size="sm" variant="secondary" wire:loading.attr="disabled" wire:target="resetPassword">
                                Reset Password
                            </x-ui.button>
                        </div>
                    </form>
                </x-ui.card>
                </div>
            </div>

            @if (auth()->user()?->is_super_admin)
                @php
                    $status = $shop->status();
                    $closedBy = $shop->closed_by ? \App\Models\User::find($shop->closed_by)?->name : null;
                    $deactivatedBy = $shop->deactivated_by ? \App\Models\User::find($shop->deactivated_by)?->name : null;
                @endphp
                <div class="mt-6 rounded-xl border border-line bg-surface p-5" data-shop-status-card>
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-sm font-semibold text-ink">Account status</h3>
                        <x-ui.badge :variant="$status->badge()">{{ $status->label() }}</x-ui.badge>
                    </div>
                    <p class="mt-1 text-xs text-ink-faint">Separate from the subscription’s paid status on the Billing tab.</p>

                    @if ($status === \App\Enums\ShopStatus::Closed)
                        <p class="mt-3 text-sm text-ink-muted" data-closed-note>
                            Closed {{ $shop->closed_at->timezone('Asia/Karachi')->format('d M Y, h:i A') }}@if ($closedBy) by {{ $closedBy }}@endif.
                            @if ($shop->close_reason) Reason: {{ $shop->close_reason }}@endif
                        </p>
                        <p class="mt-1 text-sm text-ink-muted">Nobody can sign in, nothing runs for it, and its public pages, links, store and device connections are off. Its data is kept until you delete it.@if ($shop->deactivated_at) It was inactive before closing and comes back inactive.@endif</p>
                        <div class="mt-4">
                            <x-ui.button size="sm" wire:click="reopenShop" confirm="Reopen {{ $shop->name }}? Its users can sign in again (unless it was inactive) and everything it had switched on runs again." confirm-label="Reopen">Reopen shop</x-ui.button>
                        </div>
                    @else
                        <div class="mt-4 grid gap-4 lg:grid-cols-2">
                            <div class="rounded-lg border border-line p-4" data-active-toggle>
                                <p class="text-sm font-medium text-ink">{{ $status === \App\Enums\ShopStatus::Inactive ? 'Inactive' : 'Make inactive' }}</p>
                                @if ($status === \App\Enums\ShopStatus::Inactive)
                                    <p class="mt-1 text-sm text-ink-muted">Since {{ $shop->deactivated_at->timezone('Asia/Karachi')->format('d M Y') }}@if ($deactivatedBy) ({{ $deactivatedBy }})@endif. Nobody there can sign in and no renewal reminders go out; its customers’ pages, store sync and reminders keep running.</p>
                                    <x-ui.button size="sm" class="mt-3" wire:click="makeActive">Make active</x-ui.button>
                                @else
                                    <p class="mt-1 text-sm text-ink-muted">A pause you can undo with one click: signs everyone at {{ $shop->name }} out and stops them signing in, and stops renewal reminders. Nothing else changes, so its customers notice nothing.</p>
                                    <x-ui.button size="sm" variant="secondary" class="mt-3" wire:click="makeInactive" confirm="Make {{ $shop->name }} inactive? Everyone there is signed out until you make it active again." confirm-label="Make inactive">Make inactive</x-ui.button>
                                @endif
                            </div>
                            <form wire:submit="closeShop" class="rounded-lg border border-warning/30 p-4" data-close-shop>
                                <p class="text-sm font-medium text-ink">Close shop</p>
                                <p class="mt-1 text-sm text-ink-muted">Stops everything: sign-in, scheduled work (reminders, WhatsApp, store sync, retainer billing), public pages and links, store and device connections. Its unpaid bill is cancelled and it leaves the shops list. Nothing is deleted, and you can reopen it.</p>
                                <x-ui.field label="Reason (optional)" name="closeReason" for="closeReason" class="mt-3">
                                    <x-ui.input wire:model="closeReason" id="closeReason" maxlength="500" placeholder="e.g. Asked to stop" />
                                </x-ui.field>
                                <x-ui.button type="submit" size="sm" variant="secondary" class="mt-3" confirm="Close {{ $shop->name }}? Everything stops until you reopen it." confirm-label="Close shop" wire:loading.attr="disabled" wire:target="closeShop">Close shop</x-ui.button>
                            </form>
                        </div>
                    @endif
                </div>

                @if ($status === \App\Enums\ShopStatus::Closed)
                    <div class="mt-6 rounded-xl border border-danger/20 bg-surface p-5" data-danger-zone>
                        <h3 class="text-sm font-semibold text-danger">Danger zone: delete this shop for good</h3>
                        <p class="mt-1 text-sm text-ink-muted">Permanently deletes {{ $shop->name }} and everything in it: every user and login, product, sale, customer and uploaded file. Its subscription bills and payments are kept, with its name, for HisabOKitab’s records. This can't be undone; only a backup can bring it back.</p>
                        @if ($backupStale)
                            <p class="mt-3 rounded-md bg-danger-soft px-3 py-2 text-sm text-danger" data-delete-blocked>No backup has succeeded in the last {{ config('backup.stale_after_hours') }} hours, so deleting is switched off. <a href="{{ route('admin.backups') }}" wire:navigate class="font-semibold underline">Fix backups first</a>.</p>
                        @else
                            <form wire:submit="deleteShop" class="mt-4 flex flex-wrap items-end gap-3">
                                <x-ui.field label="Type the shop's name to confirm" name="deleteConfirmName" for="deleteConfirmName" class="min-w-0 flex-1">
                                    <x-ui.input wire:model="deleteConfirmName" id="deleteConfirmName" autocomplete="off" placeholder="{{ $shop->name }}" />
                                </x-ui.field>
                                <x-ui.button type="submit" variant="danger" size="sm" confirm="Permanently delete {{ $shop->name }} and all its data? This cannot be undone." wire:loading.attr="disabled" wire:target="deleteShop">Delete shop permanently</x-ui.button>
                            </form>
                        @endif
                    </div>
                @endif
            @endif
        </div>

        <div id="shop-panel-billing" role="tabpanel" aria-labelledby="shop-tab-billing" tabindex="0" x-show="tab === 'billing'" x-cloak>
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                {{-- Full width when there are no meters to show beside it (shop not on a plan). --}}
                <div @class(['space-y-6', 'lg:col-span-2' => $meters !== [], 'lg:col-span-3' => $meters === []])>
                <x-ui.card title="Subscription">
                    @unless ($onTrial)
                        <x-slot name="actions">
                            <x-ui.button type="button" size="sm" variant="secondary" wire:click="renewSubscription">
                                Renew Now
                            </x-ui.button>
                        </x-slot>
                    @endunless

                    @unless ($shop->planFitsBusiness())
                        <x-ui.alert variant="warning" title="Plan doesn’t match business type" class="mb-4" data-plan-mismatch>
                            <p>{{ $shop->plan->adminName() }} is sold to {{ $shop->plan->business_group->label() }}, but this shop is {{ $shop->business_category?->label() ?? 'not set to any business type' }}. Its features, limits and price stay as they are until you move it.</p>
                        </x-ui.alert>
                    @endunless

                    <form wire:submit="saveSubscription" class="space-y-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <x-ui.field label="Plan" name="planId" for="planId" class="sm:col-span-2" help="With no plan yet, choose one of its kind of business’s plans. To change the plan of a shop already on one, use “Move to another plan” below.">
                                {{-- Keyed so the label follows a server-side change (a move below). --}}
                                <div wire:key="plan-select-{{ $planId }}">
                                <x-ui.select wire:model.live="planId" id="planId">
                                    <option value="">No plan</option>
                                    @foreach ($plans->groupBy(fn (Plan $plan) => $plan->groupLabel()) as $groupLabel => $groupPlans)
                                        <optgroup label="{{ $groupLabel }}">
                                            @foreach ($groupPlans as $plan)
                                                <option value="{{ $plan->id }}">{{ $plan->name }} — {{ $plan->priceLabel() }} / {{ $plan->intervalLabel() }}{{ $plan->is_active ? '' : ' (inactive)' }}</option>
                                            @endforeach
                                        </optgroup>
                                    @endforeach
                                </x-ui.select>
                                </div>
                            </x-ui.field>

                            <x-ui.field label="Plan Type" name="planType" for="planType">
                                <x-ui.select wire:model="planType" id="planType">
                                    @foreach (PlanType::cases() as $plan)
                                        <option value="{{ $plan->value }}">{{ $plan->label() }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>

                            <x-ui.field label="Status" name="subscriptionStatus" for="subscriptionStatus">
                                <x-ui.select wire:model="subscriptionStatus" id="subscriptionStatus">
                                    @foreach (SubscriptionStatus::cases() as $status)
                                        <option value="{{ $status->value }}">{{ $status->label() }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>

                            <x-ui.field label="Start Date" name="subscriptionStartDate" for="subscriptionStartDate">
                                <x-ui.input wire:model="subscriptionStartDate" id="subscriptionStartDate" type="date" />
                            </x-ui.field>

                            <x-ui.field :label="$onTrial ? 'Trial ends / first payment' : 'Expected Renewal'">
                                <p class="py-2.5 text-sm text-ink-muted" data-next-charge>
                                    {{ $nextChargeDate?->format('d M Y') ?? 'N/A' }}
                                </p>
                            </x-ui.field>

                        </div>

                        <div class="rounded-lg border border-line p-4" data-auto-billing>
                            <x-ui.checkbox wire:model="autoBilling" label="Automatic billing" />
                            <p class="mt-1 text-xs text-ink-faint">Free trial, a renewal invoice {{ config('billing.renewal_notice_days') }} days before each period ends, and every screen locked (login still works) while the trial or period has ended unpaid. Self-serve signups start on it. Off: billed by hand here, never locked. Turning it on locks the shop straight away if its renewal date above has passed.</p>
                            @if ($phase !== \App\Enums\BillingPhase::Manual)
                                <div class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                                    <x-ui.badge :variant="$phase->badge()">{{ $phase->label() }}</x-ui.badge>
                                    @if ($cycleEndsAt)
                                        <span class="text-ink-muted">
                                            {{ in_array($phase, [\App\Enums\BillingPhase::Trial, \App\Enums\BillingPhase::TrialEnded], true) ? 'Trial ends' : 'Period ends' }}
                                            {{ $cycleEndsAt->format('d M Y, g:i a') }}@if ($cycleDaysLeft > 0) · {{ $cycleDaysLeft }} {{ \Illuminate\Support\Str::plural('day', $cycleDaysLeft) }} left @endif
                                        </span>
                                    @endif
                                    @if ($phase->locks() && ! $locked)
                                        <span class="text-xs text-ink-faint">Open while a payment waits for review.</span>
                                    @endif
                                </div>
                            @endif
                        </div>

                        <div class="rounded-lg border border-line p-4" data-custom-price>
                            <p class="text-sm font-medium text-ink">Custom price</p>
                            <p class="mt-0.5 text-xs text-ink-faint">Leave blank to charge the plan’s price. A number here replaces it on this shop’s plan invoices only, until you clear it — including an unpaid one the shop hasn’t sent a payment for yet.</p>
                            <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <x-ui.field label="Price (Rs)" name="customPlanPrice" for="customPlanPrice" :help="($chosenPlan = $plans->firstWhere('id', (int) $planId)) ? 'Plan: '.$chosenPlan->priceLabel().' / '.$chosenPlan->intervalLabel() : 'No plan chosen'">
                                    <x-ui.input wire:model="customPlanPrice" id="customPlanPrice" type="number" min="0" step="0.01" placeholder="Plan price" />
                                </x-ui.field>
                            </div>
                        </div>

                        <div class="rounded-lg border border-line p-4">
                            <p class="text-sm font-medium text-ink">Usage limits</p>
                            <p class="mt-0.5 text-xs text-ink-faint">{{ $governed ? 'Leave blank to use the plan’s limit. A number here replaces it for this shop only.' : 'Not enforced — limits only apply to shops on a plan.' }}</p>
                            <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                @foreach (LimitKey::cases() as $limitKey)
                                    @php
                                        $limitHelp = $governed ? 'Plan: '.(array_key_exists($limitKey->value, $planLimits) && $planLimits[$limitKey->value] !== null ? number_format($planLimits[$limitKey->value]) : 'unlimited') : null;
                                        if ($governed && ! $limitsInUse[$limitKey->value]) {
                                            $limitHelp .= ' · Feature off for this shop ('.($limitKey === LimitKey::MarketingPostsPerMonth ? 'needs WhatsApp or Social posting' : $limitKey->feature()->label().' is off').'), so nothing is counted';
                                        }
                                    @endphp
                                    <x-ui.field :label="$limitKey->label()" :name="'limitOverrides.'.$limitKey->value" :for="'limit-override-'.$limitKey->value" :help="$limitHelp">
                                        <x-ui.input wire:model="limitOverrides.{{ $limitKey->value }}" id="limit-override-{{ $limitKey->value }}" type="number" :min="$limitKey->minimum()" placeholder="Plan default" />
                                    </x-ui.field>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex justify-end">
                            <x-ui.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="saveSubscription">
                                Save Subscription
                            </x-ui.button>
                        </div>
                    </form>
                </x-ui.card>

                @if ($governed && auth()->user()?->is_super_admin)
                    @php
                        $yesNo = fn (bool $on) => $on ? 'On' : 'Off';
                        $limitText = fn (?int $value) => $value === null ? 'Unlimited' : number_format($value);
                    @endphp
                    <x-ui.card title="Move to another plan" description="For one shop at a time. Features and limits change straight away. No invoice is made and the current period carries on; the price applies from the next renewal." data-plan-move>
                        @if ($moveReason)
                            <p class="mb-4 text-sm font-medium text-warning" data-move-reason>{{ $moveReason }}.</p>
                        @endif

                        @if ($moveCandidates->isEmpty())
                            <p class="text-sm text-ink-muted" data-move-none>No other plan on this shop’s billing interval is sold to its kind of business.</p>
                        @else
                            <div class="space-y-4">
                                <x-ui.field label="Move to" name="movePlanId" for="movePlanId">
                                    <div wire:key="move-select-{{ $movePlanId }}">
                                        <x-ui.select wire:model.live="movePlanId" id="movePlanId">
                                            <option value="">Choose a plan</option>
                                            @foreach ($moveCandidates->groupBy(fn (Plan $plan) => $plan->groupLabel()) as $groupLabel => $groupPlans)
                                                <optgroup label="{{ $groupLabel }}">
                                                    @foreach ($groupPlans as $plan)
                                                        <option value="{{ $plan->id }}">{{ $plan->name }} — {{ $plan->priceLabel() }} / {{ $plan->intervalLabel() }}{{ $plan->is_active ? '' : ' (hidden)' }}{{ $moveSuggestion?->id === $plan->id ? ' · suggested' : '' }}</option>
                                                    @endforeach
                                                </optgroup>
                                            @endforeach
                                        </x-ui.select>
                                    </div>
                                </x-ui.field>

                                @if ($movePlan && $moveComparison)
                                    @if ($moveSuggestion?->id === $movePlan->id)
                                        <p class="text-xs text-ink-muted" data-move-suggested>Suggested: the closest price among the plans this shop fits without going over a limit or losing a feature.</p>
                                    @endif

                                    <div class="overflow-x-auto rounded-lg border border-line" data-move-comparison>
                                        <table class="min-w-full text-sm">
                                            <thead class="bg-surface-sunken text-left text-xs text-ink-muted">
                                                <tr>
                                                    <th class="px-3 py-2 font-medium"></th>
                                                    <th class="px-3 py-2 font-medium">Now · {{ $shop->plan->adminName() }}</th>
                                                    <th class="px-3 py-2 font-medium">After · {{ $movePlan->adminName() }}</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-line">
                                                <tr data-move-row="price">
                                                    <td class="px-3 py-2 text-ink-muted">Price each {{ $movePlan->intervalLabel() }}</td>
                                                    <td class="px-3 py-2 text-ink">Rs {{ number_format((float) $moveComparison['price']['now'], 2) }}</td>
                                                    <td class="px-3 py-2 font-medium text-ink">Rs {{ number_format((float) ($keepPrice ? $moveComparison['price']['kept'] : $moveComparison['price']['plan']), 2) }}{{ $keepPrice ? ' (kept)' : '' }}</td>
                                                </tr>
                                                @foreach ($moveComparison['limits'] as $row)
                                                    <tr data-move-row="{{ $row['key']->value }}">
                                                        <td class="px-3 py-2 text-ink-muted">{{ $row['key']->label() }}@if ($row['used'] !== null) <span class="text-xs text-ink-faint">· uses {{ number_format($row['used']) }}</span>@endif</td>
                                                        <td class="px-3 py-2 text-ink">{{ $limitText($row['now']) }}</td>
                                                        <td @class(['px-3 py-2', 'font-medium text-danger' => $row['used'] !== null && $row['after'] !== null && $row['used'] > $row['after'], 'text-ink' => ! ($row['used'] !== null && $row['after'] !== null && $row['used'] > $row['after'])])>{{ $limitText($row['after']) }}</td>
                                                    </tr>
                                                @endforeach
                                                @foreach ($moveComparison['features'] as $row)
                                                    <tr data-move-row="{{ $row['key']->value }}">
                                                        <td class="px-3 py-2 text-ink-muted">{{ $row['key']->label() }}</td>
                                                        <td class="px-3 py-2 text-ink">{{ $yesNo($row['now']) }}</td>
                                                        <td @class(['px-3 py-2', 'font-medium text-danger' => $row['now'] && ! $row['after'], 'font-medium text-success' => ! $row['now'] && $row['after'], 'text-ink' => $row['now'] === $row['after']])>{{ $yesNo($row['after']) }}{{ $row['now'] && ! $row['after'] ? ' (loses it)' : '' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>

                                    <div class="rounded-lg border border-line p-4">
                                        <x-ui.checkbox wire:model.live="keepPrice" :label="'Keep this shop’s current price (Rs '.number_format((float) $moveComparison['price']['now'], 2).')'" />
                                        <p class="mt-1 text-xs text-ink-faint">Saved as its custom price. Unticked, it pays {{ $movePlan->name }}’s price, Rs {{ number_format((float) $moveComparison['price']['plan'], 2) }}, from its next renewal{{ $nextChargeDate ? ' on '.$nextChargeDate->format('d M Y') : '' }}.</p>
                                    </div>

                                    @if ($moveRefusal)
                                        <x-ui.alert variant="danger" data-move-refusal><p>{{ $moveRefusal }}</p></x-ui.alert>
                                    @else
                                        <div class="flex justify-end">
                                            <x-ui.button type="button" size="sm" wire:click="moveShop" wire:loading.attr="disabled" wire:target="moveShop"
                                                confirm-title="Move {{ $shop->name }}?"
                                                confirm-label="Move this shop"
                                                :confirm="'Move '.$shop->name.' from '.$shop->plan->adminName().' to '.$movePlan->adminName().' now? Its features and limits change straight away. No invoice is made and its current period carries on; from its next renewal'.($nextChargeDate ? ' on '.$nextChargeDate->format('d M Y') : '').' it pays Rs '.number_format((float) ($keepPrice ? $moveComparison['price']['kept'] : $moveComparison['price']['plan']), 2).'.'">
                                                Move {{ $shop->name }}
                                            </x-ui.button>
                                        </div>
                                    @endif
                                @endif
                            </div>
                        @endif

                        @if ($recentMoves->isNotEmpty())
                            <div class="mt-5 border-t border-line pt-4" data-move-history>
                                <p class="text-sm font-medium text-ink">Moves</p>
                                <ul class="mt-2 space-y-1.5 text-sm text-ink-muted">
                                    @foreach ($recentMoves as $move)
                                        <li>{{ $move->created_at->format('d M Y') }}: {{ $move->from_plan_name }} → {{ $move->to_plan_name }}, Rs {{ number_format((float) $move->old_price, 2) }} → Rs {{ number_format((float) $move->new_price, 2) }}{{ $move->kept_price ? ' (price kept)' : '' }}{{ $move->movedBy ? ' · '.$move->movedBy->name : '' }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </x-ui.card>
                @endif

                @if (in_array($phase, [\App\Enums\BillingPhase::Trial, \App\Enums\BillingPhase::TrialEnded], true))
                    <x-ui.card title="Extend trial" description="Gives this shop more free days, counted from the current trial end, or from now if it has already ended. An unpaid first invoice moves with it.">
                        <form wire:submit="extendTrial" class="flex flex-wrap items-end gap-3">
                            <x-ui.field label="Days to add" name="extendDays" for="extendDays">
                                <x-ui.input wire:model="extendDays" id="extendDays" type="number" min="1" max="365" class="w-32" />
                            </x-ui.field>
                            <x-ui.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="extendTrial">Extend trial</x-ui.button>
                        </form>
                    </x-ui.card>
                @endif

                    <livewire:admin.shops.billing :shop-id="$shop->id" />
                </div>

                @if ($meters !== [])
                <div class="space-y-6">
                    <x-ui.card title="Usage this month" description="Pakistan calendar month. Sales are never blocked — a shop over its sales limit is only flagged.">
                        <x-billing.usage-meters :meters="$meters" />
                        @if ($shopAddons->isNotEmpty())
                            <div class="mt-5 border-t border-line pt-4">
                                <p class="text-sm font-medium text-ink">Add-ons</p>
                                <ul class="mt-2 space-y-1.5 text-sm">
                                    @foreach ($shopAddons as $shopAddon)
                                        <li class="flex items-center justify-between gap-3">
                                            <span>{{ $shopAddon->name }}@if ($shopAddon->ends_at) <span class="text-xs text-ink-faint">· until {{ $shopAddon->ends_at->format('d M Y') }}</span>@endif</span>
                                            <x-ui.badge :variant="$shopAddon->status->badge()">{{ $shopAddon->status->label() }}</x-ui.badge>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </x-ui.card>
                </div>
                @endif
            </div>
        </div>

        <div id="shop-panel-activity" role="tabpanel" aria-labelledby="shop-tab-activity" tabindex="0" x-show="tab === 'activity'" x-cloak>
            <div class="mb-6 flex flex-wrap items-end gap-4">
                <div>
                    <x-ui.label value="Period" />
                    <div class="mt-1.5 inline-flex rounded-lg border border-line-strong p-1">
                        <button
                            type="button"
                            wire:click="setPeriodType('day')"
                            @class([
                                'rounded-md px-3 py-1.5 text-sm font-medium transition',
                                'bg-primary text-white' => $periodType === 'day',
                                'text-ink-muted hover:text-ink' => $periodType !== 'day',
                            ])
                        >
                            Day
                        </button>
                        <button
                            type="button"
                            wire:click="setPeriodType('month')"
                            @class([
                                'rounded-md px-3 py-1.5 text-sm font-medium transition',
                                'bg-primary text-white' => $periodType === 'month',
                                'text-ink-muted hover:text-ink' => $periodType !== 'month',
                            ])
                        >
                            Month
                        </button>
                    </div>
                </div>

                @if ($periodType === 'day')
                    <x-ui.field label="Date" name="day" for="day">
                        <x-ui.input wire:model.live="day" id="day" type="date" />
                    </x-ui.field>
                @else
                    <x-ui.field label="Month" name="month" for="month">
                        <x-ui.input wire:model.live="month" id="month" type="month" />
                    </x-ui.field>
                @endif
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <x-ui.stat label="Total Sales Revenue" value="Rs {{ number_format($totalRevenue, 2) }}" />
                <x-ui.stat label="Total Discount Given" value="Rs {{ number_format($totalDiscount, 2) }}" />
                <x-ui.stat label="Total Balance Loaded" value="Rs {{ number_format($totalBalanceLoaded, 2) }}" />
                <x-ui.stat label="Balance Load Fees" value="Rs {{ number_format($totalBalanceLoadFees, 2) }}" sub="Net service revenue" />
                <x-ui.stat label="Total Wallet Cash In" value="Rs {{ number_format($totalWalletCashInAmount, 2) }}" />
                <x-ui.stat label="Total Wallet Cash Out" value="Rs {{ number_format($totalWalletCashOutAmount, 2) }}" />
                <x-ui.stat label="Total Expenses" value="Rs {{ number_format($totalExpenses, 2) }}" />
                <x-ui.stat label="Stock-In Units" :value="trim(number_format($totalStockInUnits).' '.(filled($stockInMeasured = \App\Enums\QuantityUnit::summarize($stockInByUnit ?? [])) ? '· '.$stockInMeasured : ''))" />
            </div>

            <div class="mt-4 rounded-xl border border-primary/15 bg-primary-soft px-5 py-4">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-link">Net (Revenue − Expenses)</p>
                        <p class="text-xs text-link">{{ $periodLabel }}</p>
                    </div>
                    <p class="text-display text-on-primary-soft">Rs {{ number_format($netSummary, 2) }}</p>
                </div>
            </div>
        </div>

        <div id="shop-panel-access" role="tabpanel" aria-labelledby="shop-tab-access" tabindex="0" x-show="tab === 'access'" x-cloak>
            <div class="space-y-6">
                <x-ui.card title="Team" description="Every user at this shop. Deactivating a user blocks them from logging in entirely, regardless of their role.">
                    <x-ui.table stack :headers="['Name', 'Email', 'Role', 'Status', '']">
                        @foreach ($users as $user)
                            <x-ui.table-row wire:key="shop-user-{{ $user->id }}">
                                <x-ui.table-cell primary class="font-medium text-ink">{{ $user->name }}</x-ui.table-cell>
                                <x-ui.table-cell label="Email">{{ $user->loginLabel() }}</x-ui.table-cell>
                                <x-ui.table-cell label="Role">
                                    @if ($user->is_owner)
                                        <x-ui.badge variant="brand">Owner</x-ui.badge>
                                    @else
                                        {{ $user->role?->name ?? 'No role' }}
                                    @endif
                                </x-ui.table-cell>
                                <x-ui.table-cell label="Status">
                                    @if ($user->is_active)
                                        <x-ui.badge variant="success">Active</x-ui.badge>
                                    @else
                                        <x-ui.badge variant="danger">Deactivated</x-ui.badge>
                                    @endif
                                </x-ui.table-cell>
                                <x-ui.table-cell actions align="right">
                                    <x-ui.button
                                        size="sm"
                                        :variant="$user->is_active ? 'danger-ghost' : 'ghost'"
                                        wire:click="toggleUserActive({{ $user->id }})"
                                        wire:confirm="{{ $user->is_active ? 'Deactivate' : 'Activate' }} {{ $user->name }}?{{ $user->is_active ? ' They will be immediately blocked from logging in.' : '' }}"
                                    >
                                        {{ $user->is_active ? 'Deactivate' : 'Activate' }}
                                    </x-ui.button>
                                </x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>

                @php $importSwitch = FeatureKey::Import->adminSwitch(); @endphp
                <x-ui.card :title="$importSwitch['label']" :description="$importSwitch['description']">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-ink">
                            {{ $shop->import_enabled ? 'Enabled for this shop' : 'Disabled for this shop' }}
                        </span>
                        <button
                            type="button"
                            role="switch"
                            aria-checked="{{ $shop->import_enabled ? 'true' : 'false' }}"
                            aria-label="{{ $shop->import_enabled ? 'Disable' : 'Enable' }} {{ $importSwitch['label'] }}"
                            wire:click="toggleFeature('{{ FeatureKey::Import->value }}')"
                            wire:confirm="{{ $shop->import_enabled ? 'Disable' : 'Enable' }} {{ $importSwitch['label'] }} for this shop?"
                            @class([
                                'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                                'bg-success' => $shop->import_enabled,
                                'bg-line-strong' => ! $shop->import_enabled,
                            ])
                        >
                            <span
                                @class([
                                    'inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform',
                                    'translate-x-6' => $shop->import_enabled,
                                    'translate-x-1' => ! $shop->import_enabled,
                                ])
                            ></span>
                        </button>
                    </div>
                </x-ui.card>

                @if ($planRows !== [])
                    <x-ui.card title="Plan rows" description="The tools this shop’s plan sells, as this shop has them. “Plan” follows {{ $shop->plan?->name }}; On or Off is for this shop only. A tool its trade doesn’t use stays hidden whatever this says. A number here replaces the plan’s limit; blank follows it." data-plan-rows-card>
                        <div class="divide-y divide-line rounded-lg border border-line">
                            @foreach ($planRows as $state)
                                @php
                                    // A block on purpose: the inline form would pair with a later block close in this file.
                                    $row = $state['row'];
                                @endphp
                                <div class="flex flex-col gap-2 px-4 py-2.5 sm:flex-row sm:items-center sm:justify-between" wire:key="plan-row-{{ $row->key }}" data-shop-plan-row="{{ $row->key }}">
                                    <div class="min-w-0">
                                        <span @class(['text-sm font-medium', 'text-ink' => $state['on'], 'text-ink-faint line-through' => ! $state['on']])>{{ $row->displayLabel() }}</span>
                                        @if ($state['used'] !== null)
                                            <p class="text-xs text-ink-faint">{{ number_format($state['used']) }} used · {{ $row->amountLabel($state['limit']) }}</p>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-2">
                                        @if ($row->countable() && $row->limitKey === null)
                                            <input type="number" min="0" placeholder="Plan" value="{{ ($shop->limit_overrides ?? [])[$row->key] ?? '' }}" wire:change="setRowLimit('{{ $row->key }}', $event.target.value)" class="w-24 rounded-md border border-line bg-surface px-2 py-1 text-sm" aria-label="{{ $row->label }} limit for this shop" />
                                        @endif
                                        <select wire:change="setRowOverride('{{ $row->key }}', $event.target.value)" class="rounded-md border border-line bg-surface px-2 py-1 text-sm" aria-label="{{ $row->label }} for this shop">
                                            <option value="plan" @selected($state['override'] === null)>Plan</option>
                                            <option value="on" @selected($state['override'] === true)>On</option>
                                            <option value="off" @selected($state['override'] === false)>Off</option>
                                        </select>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </x-ui.card>
                @endif

                <x-ui.card title="Module Access" description="One switch per module. Off means no one at this shop, the owner included, can reach any part of it, whatever their role allows.">
                    @if ($governed && $featureOverrides->isNotEmpty())
                        <div class="mb-6 rounded-lg bg-primary-soft/60 px-4 py-2.5 text-xs text-ink-muted">
                            Switches marked “Plan” follow the <span class="font-semibold">{{ $shop->plan?->name }}</span> plan. These differ from the plan for this shop only:
                            @foreach ($featureOverrides as $override)
                                <span class="mt-1 flex items-center justify-between gap-2">
                                    <span>{{ $override['label'] }}: <span class="font-semibold">{{ $override['value'] ? 'on' : 'off' }}</span> here, plan says {{ $override['plan'] === null ? 'nothing' : ($override['plan'] ? 'on' : 'off') }}</span>
                                    <button type="button" wire:click="usePlanDefault('{{ $override['key'] }}')" class="font-semibold text-link hover:underline">Use plan default</button>
                                </span>
                            @endforeach
                        </div>
                    @endif

                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        @foreach ($groupedModules as $groupLabel => $groupModules)
                            <div>
                                <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">{{ $groupLabel }}</h3>
                                <div class="divide-y divide-line rounded-lg border border-line">
                                    @foreach ($groupModules as $module)
                                        @php
                                            $available = $this->moduleAvailable($module);
                                            $enabled = $available && $this->moduleOn($module);
                                            $feature = $module->feature();
                                            $confirm = ($enabled ? 'Turn off ' : 'Turn on ').$module->label().' for this shop?'.($feature ? ' '.$feature->adminSwitch()['description'] : '');
                                        @endphp
                                        <div @class(['flex items-center justify-between gap-3 px-4 py-2.5', 'opacity-60' => ! $available]) wire:key="module-{{ $module->value }}" @if (! $available) data-module-unavailable="{{ $module->value }}" @endif>
                                            <div class="min-w-0">
                                                <span class="text-sm font-medium text-ink">{{ $module->label() }}</span>
                                                @if (! $available)
                                                    <p class="text-xs text-ink-faint">{{ $this->moduleNeeds($module) }}</p>
                                                @endif
                                                @if ($feature && $governed && $feature->planControlled())
                                                    <x-ui.badge class="ml-1">Plan</x-ui.badge>
                                                @endif
                                                @if ($module->includesLabel($shop))
                                                    <p class="text-xs text-ink-faint">{{ $module->includesLabel($shop) }}</p>
                                                @endif
                                                @if ($shop->isScreenHidden($module->mainScreen()))
                                                    <p class="text-xs text-ink-faint">Hidden by the shop in Settings → Modules</p>
                                                @endif
                                            </div>
                                            <button
                                                type="button"
                                                role="switch"
                                                aria-checked="{{ $enabled ? 'true' : 'false' }}"
                                                aria-label="{{ $enabled ? 'Turn off' : 'Turn on' }} {{ $module->label() }}"
                                                @if ($available)
                                                    wire:click="toggleModule('{{ $module->value }}')"
                                                    wire:confirm="{{ $confirm }}"
                                                @else
                                                    disabled
                                                    title="{{ $this->moduleNeeds($module) }}"
                                                @endif
                                                @class([
                                                    'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                                                    'cursor-not-allowed' => ! $available,
                                                    'bg-success' => $enabled,
                                                    'bg-line-strong' => ! $enabled,
                                                ])
                                            >
                                                <span
                                                    @class([
                                                        'inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform',
                                                        'translate-x-6' => $enabled,
                                                        'translate-x-1' => ! $enabled,
                                                    ])
                                                ></span>
                                            </button>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach

                        <div>
                            <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-ink-faint">Other features</h3>
                            <p class="mb-2 text-xs text-ink-faint">Capabilities inside existing screens, with no screen of their own.</p>
                            <div class="divide-y divide-line rounded-lg border border-line">
                                @foreach ($otherFeatures as $feature)
                                    @php
                                        $switch = $feature->adminSwitch();
                                        $on = (bool) $shop->{$feature->column()};
                                    @endphp
                                    <div class="flex items-center justify-between gap-3 px-4 py-2.5" wire:key="feature-switch-{{ $feature->value }}">
                                        <div>
                                            <span class="text-sm font-medium text-ink">{{ $switch['label'] }}</span>
                                            @if ($governed && $feature->planControlled())
                                                <x-ui.badge class="ml-1">Plan</x-ui.badge>
                                            @endif
                                            <p class="text-xs text-ink-faint">{{ $switch['description'] }}</p>
                                        </div>
                                        <button
                                            type="button"
                                            role="switch"
                                            aria-checked="{{ $on ? 'true' : 'false' }}"
                                            aria-label="{{ $on ? 'Disable' : 'Enable' }} {{ $switch['label'] }}"
                                            wire:click="toggleFeature('{{ $feature->value }}')"
                                            wire:confirm="{{ $on ? 'Disable' : 'Enable' }} {{ $switch['label'] }} for this shop?"
                                            @class([
                                                'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                                                'bg-success' => $on,
                                                'bg-line-strong' => ! $on,
                                            ])
                                        >
                                            <span
                                                @class([
                                                    'inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform',
                                                    'translate-x-6' => $on,
                                                    'translate-x-1' => ! $on,
                                                ])
                                            ></span>
                                        </button>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </x-ui.card>
            </div>
        </div>
    </div>
</div>
