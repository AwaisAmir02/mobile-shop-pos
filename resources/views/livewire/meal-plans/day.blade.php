<?php

use App\Actions\MealPlanBilling;
use App\Actions\MealPlans;
use App\Livewire\Concerns\Toasts;
use App\Models\MealPlan;
use App\Models\MealPlanItem;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * One day's tiffins or standing orders (meal-plans.index): who gets what,
 * what to make in all, and a skip for a customer who doesn't want that day
 * or a run of days. A day that isn't skipped counts as delivered.
 */
new class extends Component
{
    use Toasts;

    #[Url(as: 'day')]
    public string $date = '';

    public ?int $skipPlanId = null;
    public string $skipFrom = '';
    public string $skipTo = '';
    public string $skipReason = '';

    public function mount(): void
    {
        $this->date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->date) && strtotime($this->date) ? $this->date : BatchExpiry::today();
    }

    public function move(int $days): void
    {
        $this->date = CarbonImmutable::parse($this->date)->addDays($days)->toDateString();
    }

    public function toggle(int $planId, bool $skipped): void
    {
        try {
            $plan = MealPlan::findOrFail($planId);
            $skipped ? MealPlans::unskip($plan, $this->date) : MealPlans::skip($plan, $this->date, null, null, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($skipped ? 'Delivering that day after all.' : 'Skipped that day.');
    }

    public function openSkip(int $planId): void
    {
        $this->resetErrorBag();
        $this->skipPlanId = $planId;
        $this->skipFrom = $this->date;
        $this->skipTo = '';
        $this->skipReason = '';
        $this->dispatch('open-modal', name: 'meal-plan-skip');
    }

    public function saveSkip(): void
    {
        try {
            $count = MealPlans::skip(MealPlan::findOrFail($this->skipPlanId), $this->skipFrom, $this->skipTo, $this->skipReason, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'meal-plan-skip');
        $this->toastSuccess($count === 1 ? '1 delivery day skipped.' : $count.' delivery days skipped.');
    }

    public function with(): array
    {
        $day = CarbonImmutable::parse($this->date);
        $rows = MealPlanBilling::day($day);
        $make = [];

        foreach ($rows as $row) {
            if ($row['skipped']) {
                continue;
            }

            foreach ($row['items'] as $item) {
                /** @var MealPlanItem $item */
                $key = $item->product_id ? 'p'.$item->product_id : ($item->menu_item_id ? 'm'.$item->menu_item_id : 'n'.mb_strtolower($item->name));
                $make[$key] = ['name' => $item->name, 'quantity' => Quantity::add($make[$key]['quantity'] ?? 0, $item->quantity)];
            }
        }

        uasort($make, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return [
            'day' => $day,
            'rows' => $rows,
            'make' => $make,
            'delivering' => count(array_filter($rows, fn (array $row) => ! $row['skipped'])),
        ];
    }
}; ?>

<div data-meal-plan-day>
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <x-ui.button size="sm" variant="ghost" wire:click="move(-1)" aria-label="Day before">‹</x-ui.button>
        <div class="w-44"><x-ui.input wire:model.live="date" type="date" aria-label="Day" /></div>
        <x-ui.button size="sm" variant="ghost" wire:click="move(1)" aria-label="Day after">›</x-ui.button>
        <span class="text-sm text-ink-muted">{{ $day->format('l') }} · {{ $delivering }} to deliver</span>
    </div>

    @if ($rows === [])
        <x-ui.empty-state title="Nothing that day" description="No plan delivers on this day." />
    @else
        @if ($make !== [])
            <x-ui.card title="To make" description="Everything going out that day, skips left out." class="mb-4" data-to-make>
                <ul class="grid gap-1 text-sm text-ink sm:grid-cols-2">
                    @foreach ($make as $key => $line)
                        <li wire:key="make-{{ $key }}"><span class="font-semibold">{{ Quantity::plain($line['quantity']) }}</span> × {{ $line['name'] }}</li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif

        <x-ui.table :headers="['Customer', 'Delivers', '']" data-day-rows>
            @foreach ($rows as $row)
                @php($plan = $row['plan'])
                <tr wire:key="day-{{ $plan->id }}" @class(['opacity-60' => $row['skipped']]) data-day-plan="{{ $plan->id }}">
                    <td class="px-4 py-3 align-top text-sm">
                        <div class="font-semibold text-ink">{{ $plan->customer?->business_name ?: $plan->customer?->name }}</div>
                        <div class="text-xs text-ink-faint">{{ $plan->name }}{{ $plan->delivery_time ? ' · '.$plan->delivery_time : '' }}</div>
                        @if ($plan->delivery_address)<div class="text-xs text-ink-faint">{{ $plan->delivery_address }}</div>@endif
                    </td>
                    <td class="px-4 py-3 align-top text-sm text-ink">
                        @if ($row['skipped'])
                            <x-ui.badge variant="neutral">Skipped</x-ui.badge>
                        @else
                            @foreach ($row['items'] as $item)
                                <div>{{ $item->quantityLabel() }} × {{ $item->name }}</div>
                            @endforeach
                            @if ($plan->note)<div class="text-xs text-ink-faint">{{ $plan->note }}</div>@endif
                        @endif
                    </td>
                    <td class="px-4 py-3 text-right align-top">
                        @if ($plan->isActive())
                            <div class="flex flex-col items-end gap-1">
                                <x-ui.button size="sm" variant="ghost" wire:click="toggle({{ $plan->id }}, {{ $row['skipped'] ? 'true' : 'false' }})"
                                    data-toggle-skip="{{ $plan->id }}">{{ $row['skipped'] ? 'Deliver' : 'Skip' }}</x-ui.button>
                                @unless ($row['skipped'])
                                    <button type="button" class="text-xs text-link" wire:click="openSkip({{ $plan->id }})">Skip days…</button>
                                @endunless
                            </div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="meal-plan-skip" max-width="md">
        <form wire:submit="saveSkip" class="space-y-4 p-6" data-skip-form>
            <h2 class="text-lg font-bold text-ink">Skip days</h2>
            <p class="text-sm text-ink-muted">The customer is away or wants none: nothing goes out on those days, and a plan billed for what it delivers isn't charged for them.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="From" name="skipFrom" for="skipFrom"><x-ui.input wire:model="skipFrom" id="skipFrom" type="date" /></x-ui.field>
                <x-ui.field label="To" name="skipTo" for="skipTo" help="Blank: that day only"><x-ui.input wire:model="skipTo" id="skipTo" type="date" /></x-ui.field>
            </div>
            <x-ui.field label="Why" name="skipReason" for="skipReason" help="Optional"><x-ui.input wire:model="skipReason" id="skipReason" placeholder="Out of town" /></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'meal-plan-skip' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Skip</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
