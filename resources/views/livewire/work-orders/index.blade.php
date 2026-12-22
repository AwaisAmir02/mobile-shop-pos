<?php

use App\Actions\WorkOrders;
use App\Actions\WorkOrderSchedule;
use App\Enums\RecipeOwner;
use App\Enums\WorkOrderPriority;
use App\Enums\WorkOrderStatus;
use App\Livewire\Concerns\SchedulesWorkOrders;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Support\BatchExpiry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * A factory's work orders (Company group P2, App\Actions\WorkOrders): what is
 * planned, in progress (materials issued, held as work in progress) and done,
 * made in-house or by a job worker. Each order is worked on its own page.
 * With production planning the open ones are in the order they
 * should be worked on, marked late or short of materials, and on a calendar.
 */
new #[Layout('layouts.app')] #[Title('Work Orders')] class extends Component
{
    use SchedulesWorkOrders, Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    #[Url(except: '')]
    public string $month = '';

    public string $productId = '';
    public string $quantity = '';
    public string $dueOn = '';
    public string $madeBy = 'in_house';
    public string $jobWorkerId = '';
    public string $note = '';

    public function openForm(): void
    {
        $this->reset('productId', 'quantity', 'dueOn', 'jobWorkerId', 'note');
        $this->madeBy = 'in_house';
        $this->fillSchedule(null);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'work-order-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();

        if ($this->madeBy === 'job_worker' && $this->jobWorkerId === '') {
            $this->addError('jobWorkerId', 'Choose the job worker.');

            return;
        }

        try {
            $jobWorkerId = $this->madeBy === 'job_worker' ? (int) $this->jobWorkerId : null;
            $order = WorkOrders::create(Auth::user()->shop_id, (int) $this->productId, $this->quantity, $this->dueOn ?: null, $jobWorkerId, $this->note, Auth::id(), $this->scheduleInput());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'work-order-form');
        $this->redirectRoute('work-orders.show', $order, navigate: true);
    }

    public function with(): array
    {
        $withRecipe = RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->distinct()->pluck('recipeable_id')->all();
        $planning = $this->plansProduction();
        $calendar = $planning && $this->show === 'calendar';
        $orders = WorkOrder::query()->with(['product', 'jobWorker', 'salesOrder.customer', 'parent'])
            ->when($this->show !== 'closed', fn ($q) => $q->open(), fn ($q) => $q->whereNotIn('status', [WorkOrderStatus::Planned->value, WorkOrderStatus::Issued->value]))
            ->orderByDesc('number')->limit($planning ? 500 : 200)->get();

        return [
            'planning' => $planning,
            'today' => BatchExpiry::today(),
            'shortages' => $planning && $this->show !== 'closed' && ! $calendar ? WorkOrderSchedule::shortages(Auth::user()->shop_id) : [],
            'calendar' => $calendar ? $this->calendar(WorkOrderSchedule::sorted($orders)) : null,
            'salesOrders' => $this->salesOrderOptions(),
            'seesSalesOrders' => $this->seesSalesOrders(),
            'orders' => $planning && $this->show !== 'closed' ? WorkOrderSchedule::sorted($orders) : $orders,
            'products' => Product::query()->whereIn('id', $withRecipe)->orderBy('name')->get(['id', 'name', 'unit']),
            'vendors' => Vendor::query()->orderBy('name')->limit(500)->get(['id', 'name']),
        ];
    }

    /**
     * The month's days from the Monday before it, with the open orders on each.
     *
     * @return array{label: string, previous: string, next: string, days: array<string, array{inMonth: bool, orders: Collection}>, undated: Collection}
     */
    protected function calendar(Collection $orders): array
    {
        $first = CarbonImmutable::parse((preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) ? $this->month : substr(BatchExpiry::today(), 0, 7)).'-01');
        // Planned dates, or for an order with none, the day it is due.
        $spans = $orders->mapWithKeys(fn (WorkOrder $order) => [$order->id => [
            ($order->planned_start ?? $order->planned_finish ?? $order->due_on)?->toDateString(),
            ($order->planned_finish ?? $order->planned_start ?? $order->due_on)?->toDateString(),
        ]]);
        $days = [];

        for ($day = $first->startOfWeek(CarbonImmutable::MONDAY); $day->lte($first->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY)); $day = $day->addDay()) {
            $date = $day->toDateString();
            $on = fn (WorkOrder $order) => $spans[$order->id][0] !== null && $spans[$order->id][0] <= $date && $date <= $spans[$order->id][1];
            $days[$date] = ['inMonth' => $day->month === $first->month, 'orders' => $orders->filter($on)->values()];
        }

        return [
            'label' => $first->format('F Y'), 'previous' => $first->subMonth()->format('Y-m'), 'next' => $first->addMonth()->format('Y-m'),
            'days' => $days, 'undated' => $orders->filter(fn (WorkOrder $order) => $spans[$order->id][0] === null)->values(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Made over days, in-house or by a job worker">Work Orders</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="$planning ? ['open' => 'Open', 'calendar' => 'Calendar', 'closed' => 'Closed'] : ['open' => 'Open', 'closed' => 'Completed & cancelled']" label="Show" class="{{ $planning ? 'w-full sm:w-80' : 'max-w-md' }}" />
        <div class="flex flex-wrap gap-2">
            @if ($planning)
                <x-ui.button variant="secondary" href="{{ route('work-orders.plan') }}" wire:navigate data-plan-production>Plan Production</x-ui.button>
            @endif
            <x-ui.button wire:click="openForm" data-new-work-order>New Work Order</x-ui.button>
        </div>
    </div>

    @if ($calendar)
        @include('livewire.work-orders.partials.calendar')
    @elseif ($orders->isEmpty())
        <x-ui.empty-state title="No work orders here" description="Plan a quantity of a product with a bill of materials, issue its materials, and complete it as the goods are made." />
    @elseif ($planning)
        <x-ui.table stack :headers="['Order', 'Making', 'Planned', 'Due', 'Materials', '']" data-work-orders>
            @foreach ($orders as $order)
                @php($late = $order->lateNote($today))
                <tr wire:key="work-order-{{ $order->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $order->reference() }}
                        @if ($order->isOpen() && $order->priority !== WorkOrderPriority::Normal)<x-ui.badge :variant="match ($order->priority) { WorkOrderPriority::Urgent => 'danger', WorkOrderPriority::High => 'warning', default => 'neutral' }">{{ $order->priority->label() }}</x-ui.badge>@endif
                        <span class="block text-xs font-normal text-ink-faint">{{ $order->status->label() }}{{ $order->jobWorker ? ' · '.$order->jobWorker->name : '' }}</span>
                    </td>
                    <td data-label="Making" class="px-4 py-2.5 text-sm text-ink">{{ $order->product?->unit->amount($order->quantity) }} {{ $order->product?->name }}
                        @if ($order->parent || $order->salesOrder)<span class="block text-xs text-ink-faint">For {{ implode(' · ', array_filter([$order->parent?->reference(), $order->salesOrder ? $order->salesOrder->number().($seesSalesOrders ? ' '.$order->salesOrder->customer?->displayName() : '') : null])) }}</span>@endif
                    </td>
                    <td data-label="Planned" class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->plannedDates() ?? '—' }}</td>
                    <td data-label="Due" class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->due_on?->format('d M Y') ?? '—' }}@if ($late)<span class="block text-xs font-semibold text-danger" data-late>{{ $late }}</span>@endif</td>
                    <td data-label="Materials" class="px-4 py-2.5 text-sm" data-materials>
                        @if (! $order->isOpen())
                            <span class="text-ink-faint">—</span>
                        @elseif (! array_key_exists($order->id, $shortages))
                            <span class="text-ink-muted">Issued</span>
                        @elseif ($shortages[$order->id] === [])
                            <x-ui.badge variant="success">Ready</x-ui.badge>
                        @else
                            <x-ui.badge variant="warning">Short</x-ui.badge><span class="mt-0.5 block text-xs text-ink-faint">{{ collect($shortages[$order->id])->take(3)->map(fn ($row) => $row['product']->unit->amount($row['short']).' '.$row['product']->name)->implode(', ') }}{{ count($shortages[$order->id]) > 3 ? ' and '.(count($shortages[$order->id]) - 3).' more' : '' }}</span>
                        @endif
                    </td>
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm"><a href="{{ route('work-orders.show', $order) }}" wire:navigate class="text-xs font-semibold text-link">Open</a></td>
                </tr>
            @endforeach
        </x-ui.table>
        @if ($show === 'open')
            <p class="mt-3 text-xs text-ink-faint">Most urgent first, then the soonest to start. Stock is counted in that order, so two orders that need the same material aren't both marked ready.</p>
        @endif
    @else
        <x-ui.table :headers="['Order', 'Making', 'Issued for', 'Made by', 'Due', '']" data-work-orders>
            @foreach ($orders as $order)
                <tr wire:key="work-order-{{ $order->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $order->reference() }}<span class="block text-xs font-normal text-ink-faint">{{ $order->status->label() }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $order->product?->unit->amount($order->quantity) }} {{ $order->product?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ \App\Support\Quantity::plain($order->issued_quantity) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->jobWorker?->name ?? 'In-house' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->due_on?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-right text-sm"><a href="{{ route('work-orders.show', $order) }}" wire:navigate class="text-xs font-semibold text-link">Open</a></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="work-order-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-work-order-form>
            <h2 class="text-lg font-bold text-ink">New work order</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Make" name="productId" for="woProduct" help="Products with a bill of materials">
                    <select wire:model="productId" id="woProduct" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Quantity" name="quantity" for="woQuantity"><x-ui.input wire:model="quantity" id="woQuantity" type="number" min="0" step="any" /></x-ui.field>
                <x-ui.field label="Due" name="dueOn" for="woDue" help="Optional"><x-ui.input wire:model="dueOn" id="woDue" type="date" /></x-ui.field>
                @if ($planning)
                    @include('livewire.work-orders.partials.schedule-fields')
                @endif
                <x-ui.field label="Made by" name="madeBy" for="woMadeBy">
                    <select wire:model.live="madeBy" id="woMadeBy" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="in_house">In-house</option>
                        <option value="job_worker">A job worker (stitching, dyeing…)</option>
                    </select>
                </x-ui.field>
                @if ($madeBy === 'job_worker')
                    <x-ui.field label="Job worker" name="jobWorkerId" for="woJobWorker" help="From your vendors: what they charge is owed to them">
                        <select wire:model="jobWorkerId" id="woJobWorker" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">Choose…</option>
                            @foreach ($vendors as $vendor)
                                <option value="{{ $vendor->id }}">{{ $vendor->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                @endif
            </div>
            <x-ui.field label="Note" name="note" for="woNote" help="Optional"><x-ui.input wire:model="note" id="woNote" maxlength="500" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'work-order-form' })">Cancel</x-ui.button><x-ui.button type="submit">Plan it</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
