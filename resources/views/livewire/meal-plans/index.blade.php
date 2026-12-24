<?php

use App\Actions\MealPlanBilling;
use App\Actions\MealPlans;
use App\Enums\FoodTool;
use App\Enums\MealPlanCycle;
use App\Enums\MealPlanPricing;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\MealPlan;
use App\Models\MealPlanBill;
use App\Models\MenuItem;
use App\Models\Product;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Tiffin plans (home kitchen) and standing orders (bakery), App\Actions\MealPlans:
 * the day's deliveries (meal-plans.day) and the plans themselves, each billed
 * by itself every period (MealPlanBilling, the daily meal-plans:bill run).
 */
new #[Layout('layouts.app')] class extends Component
{
    use Toasts;

    #[Url(as: 'tab')]
    public string $tab = 'day';

    public ?int $editingId = null;

    public string $customerId = '';
    public string $name = '';
    /** @var list<string> */
    public array $weekdays = ['1', '2', '3', '4', '5', '6'];
    public string $cycle = 'monthly';
    public string $pricing = 'per_delivery';
    public string $cyclePrice = '';
    public string $startsOn = '';
    public string $endsOn = '';
    public string $deliveryAddress = '';
    public string $deliveryTime = '';
    public string $note = '';
    /** @var list<array{source: string, name: string, weekday: string, quantity: string, unit_price: string}> */
    public array $lines = [];

    public function mount(): void
    {
        $this->tab = in_array($this->tab, ['day', 'plans'], true) ? $this->tab : 'day';
    }

    public function rendering($view): void
    {
        $view->title(MealPlans::title(Auth::user()->shop));
    }

    public function openForm(?int $id = null): void
    {
        $this->resetErrorBag();
        $plan = $id ? MealPlan::with('items')->findOrFail($id) : null;
        $this->editingId = $plan?->id;
        $this->customerId = (string) ($plan?->customer_id ?? '');
        $this->name = (string) ($plan?->name ?? '');
        $this->weekdays = $plan ? array_map('strval', $plan->weekdays) : ['1', '2', '3', '4', '5', '6'];
        $this->cycle = $plan?->cycle->value ?? MealPlanCycle::Monthly->value;
        $this->pricing = $plan?->pricing->value ?? MealPlanPricing::PerDelivery->value;
        $this->cyclePrice = $plan?->cycle_price !== null ? (string) (0 + $plan->cycle_price) : '';
        $this->startsOn = $plan?->starts_on->toDateString() ?? BatchExpiry::today();
        $this->endsOn = (string) $plan?->ends_on?->toDateString();
        $this->deliveryAddress = (string) $plan?->delivery_address;
        $this->deliveryTime = (string) $plan?->delivery_time;
        $this->note = (string) $plan?->note;
        $this->lines = $plan
            ? $plan->items->map(fn ($item) => [
                'source' => $item->product_id ? 'p:'.$item->product_id : ($item->menu_item_id ? 'm:'.$item->menu_item_id : ''),
                'name' => $item->name, 'weekday' => (string) $item->weekday, 'quantity' => $item->quantityLabel(), 'unit_price' => (string) (0 + $item->unit_price),
            ])->all()
            : [];

        if ($this->lines === []) {
            $this->addLine();
        }

        $this->dispatch('open-modal', name: 'meal-plan-form');
    }

    public function addLine(): void
    {
        if (count($this->lines) < MealPlans::MAX_LINES) {
            $this->lines[] = ['source' => '', 'name' => '', 'weekday' => '', 'quantity' => '1', 'unit_price' => ''];
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    /** Choosing an item fills in its name and price, still changeable. */
    public function updatedLines(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key), 2, null);

        if ($field !== 'source' || ! isset($this->lines[(int) $index])) {
            return;
        }

        $item = str_starts_with((string) $value, 'p:') ? Product::find((int) substr($value, 2))
            : (str_starts_with((string) $value, 'm:') ? MenuItem::find((int) substr($value, 2)) : null);

        if ($item !== null) {
            $this->lines[(int) $index]['name'] = $item->name;
            $this->lines[(int) $index]['unit_price'] = (string) (0 + $item->price);
        }
    }

    public function save(): void
    {
        try {
            MealPlans::save(Auth::user()->shop, $this->editingId ? MealPlan::findOrFail($this->editingId) : null, [
                'customer_id' => $this->customerId, 'name' => $this->name, 'weekdays' => $this->weekdays, 'cycle' => $this->cycle,
                'pricing' => $this->pricing, 'cycle_price' => $this->cyclePrice, 'starts_on' => $this->startsOn, 'ends_on' => $this->endsOn,
                'delivery_address' => $this->deliveryAddress, 'delivery_time' => $this->deliveryTime, 'note' => $this->note,
            ], $this->lines, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'meal-plan-form');
        $this->toastSuccess('Saved. It bills itself each period; changes apply to periods not billed yet.');
    }

    public function end(int $id): void
    {
        MealPlans::end(MealPlan::findOrFail($id));
        $this->toastSuccess('Ended. Periods already delivered are still billed.');
    }

    public function billNow(int $id): void
    {
        $this->attempt(function () use ($id) {
            $sale = MealPlanBilling::billNow(MealPlan::findOrFail($id), Auth::id());

            return $sale ? 'Billed as '.$sale->invoiceNumber().'.' : 'Nothing was delivered in that period, so there is no bill.';
        });
    }

    public function billAgain(int $billId): void
    {
        $this->attempt(function () use ($billId) {
            $sale = MealPlanBilling::billAgain(MealPlanBill::findOrFail($billId), Auth::id());

            return $sale ? 'Billed again as '.$sale->invoiceNumber().'.' : 'Nothing was delivered in that period, so there is no bill.';
        });
    }

    protected function attempt(\Closure $action): void
    {
        try {
            $this->toastSuccess($action());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return [
            'title' => MealPlans::title($shop),
            'plans' => $this->tab === 'plans'
                ? MealPlan::query()->with(['customer', 'items', 'bills' => fn ($q) => $q->limit(200), 'bills.sale'])
                    ->orderByRaw("FIELD(status, 'active', 'ended')")->orderBy('name')->limit(300)->get()
                : collect(),
            'customers' => Customer::query()->orderBy('name')->limit(500)->get(['id', 'name', 'business_name']),
            'products' => Product::query()->whereNull('archived_at')->orderBy('name')->limit(500)->get(['id', 'name']),
            'menuItems' => $shop->usesTool(FoodTool::Menu) ? MenuItem::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name']) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="The same delivery on set days, billed by itself each period">{{ $title }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex justify-end" data-page-actions>
        <x-ui.button wire:click="openForm" data-new-meal-plan>New plan</x-ui.button>
    </div>

    <nav class="mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="Views">
        @foreach (['day' => 'Deliveries', 'plans' => 'Plans'] as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')"
                class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-semibold {{ $tab === $key ? 'border-primary text-ink' : 'border-transparent text-ink-muted hover:text-ink' }}"
                data-tab="{{ $key }}">{{ $label }}</button>
        @endforeach
    </nav>

    @if ($tab === 'day')
        <livewire:meal-plans.day />
    @else
        @include('livewire.meal-plans.partials.list')
    @endif

    @include('livewire.meal-plans.partials.form')
</div>
