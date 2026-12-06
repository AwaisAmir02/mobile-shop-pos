<?php

use App\Actions\WorkOrders;
use App\Enums\RecipeOwner;
use App\Enums\WorkOrderStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\Vendor;
use App\Models\WorkOrder;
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
 */
new #[Layout('layouts.app')] #[Title('Work Orders')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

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
            $order = WorkOrders::create(Auth::user()->shop_id, (int) $this->productId, $this->quantity, $this->dueOn ?: null, $this->madeBy === 'job_worker' ? (int) $this->jobWorkerId : null, $this->note, Auth::id());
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
        $open = [WorkOrderStatus::Planned->value, WorkOrderStatus::Issued->value];

        return [
            'orders' => WorkOrder::query()->with(['product', 'jobWorker'])
                ->when($this->show === 'open', fn ($q) => $q->whereIn('status', $open), fn ($q) => $q->whereNotIn('status', $open))
                ->orderByDesc('number')->limit(200)->get(),
            'products' => Product::query()->whereIn('id', $withRecipe)->orderBy('name')->get(['id', 'name', 'unit']),
            'vendors' => Vendor::query()->orderBy('name')->limit(500)->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Made over days, in-house or by a job worker">Work Orders</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Open', 'closed' => 'Completed & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openForm" data-new-work-order>New Work Order</x-ui.button>
    </div>

    @if ($orders->isEmpty())
        <x-ui.empty-state title="No work orders here" description="Plan a quantity of a product with a bill of materials, issue its materials, and complete it as the goods are made." />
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
