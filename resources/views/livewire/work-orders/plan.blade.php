<?php

use App\Actions\ProductionPlans;
use App\Actions\PurchaseSuggestions;
use App\Enums\RecipeOwner;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\SchedulesWorkOrders;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\WorkOrder;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Plan production (App\Actions\ProductionPlans): what
 * making a quantity takes all the way down, less what is in stock or coming,
 * and in one click the work orders for it and for every part that is short.
 * Opened with ?order= it plans the parts of an order already there.
 */
new #[Layout('layouts.app')] #[Title('Plan Production')] class extends Component
{
    use SchedulesWorkOrders, Toasts;

    #[Url(as: 'order', except: '')]
    public string $orderId = '';

    #[Url(as: 'product', except: '')]
    public string $productId = '';

    #[Url(except: '')]
    public string $quantity = '';

    public string $dueOn = '';

    public function mount(): void
    {
        if (($order = $this->order()) !== null) {
            abort_unless($order->isOpen(), 404);
            $this->productId = (string) $order->product_id;
            $this->quantity = Quantity::plain(max(0, (float) Quantity::subtract($order->quantity, $order->issued_quantity)));
        }
    }

    protected function order(): ?WorkOrder
    {
        return $this->orderId !== '' ? WorkOrder::with('product')->findOrFail((int) $this->orderId) : null;
    }

    public function plan(): void
    {
        $this->resetErrorBag();
        $order = $this->order();
        // An order's parts are for what it still has to be issued, whatever the page was sent.
        $product = $order?->product ?? Product::findOrFail((int) $this->productId);
        $quantity = $order !== null ? Quantity::subtract($order->quantity, $order->issued_quantity) : $this->quantity;

        if ($order === null) {
            $product->unit->assertQuantity($quantity, 'quantity', $product->name);
        }

        try {
            $planned = ProductionPlans::plan(Auth::user()->shop, $product, $quantity, $order, $this->scheduleInput() + ['due_on' => $this->dueOn ?: null], Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            throw $e;
        }

        $parts = $planned->parts()->open()->count();
        session()->flash('success', 'Planned'.($parts > 0 ? ', with '.$parts.' '.($parts === 1 ? 'order for a part' : 'orders for its parts') : '').'. Nothing has left stock.');
        $this->redirectRoute('work-orders.show', $planned, navigate: true);
    }

    public function with(): array
    {
        $order = $this->order();
        $product = $order?->product ?? ($this->productId !== '' ? Product::find((int) $this->productId) : null);
        $rows = null;
        $problem = null;

        if ($product !== null && is_numeric($this->quantity) && (float) $this->quantity > 0 && (float) $this->quantity <= Quantity::MAX) {
            try {
                $rows = ProductionPlans::explode(Auth::user()->shop, $product, $this->quantity, $order);
            } catch (ValidationException $e) {
                $problem = collect($e->errors())->flatten()->first();
            }
        }

        return [
            'order' => $order,
            'product' => $product,
            'rows' => $rows,
            'problem' => $problem,
            'products' => Product::query()->whereIn('id', RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->select('recipeable_id'))->orderBy('name')->get(['id', 'name', 'unit']),
            'salesOrders' => $this->salesOrderOptions(),
            'suggests' => PurchaseSuggestions::enabled(Auth::user()->shop) && Auth::user()->hasAccessTo(ShopScreen::PurchaseOrders),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('work-orders.index') }}" back-label="Work Orders" subtitle="Every part and material it takes, all the way down">Plan Production</x-ui.page-header>
    </x-slot>

    <form wire:submit="plan" data-plan-form>
        <x-ui.card class="mb-6">
            @if ($order)
                <p class="text-sm text-ink">Parts for <a href="{{ route('work-orders.show', $order) }}" wire:navigate class="font-semibold text-link">{{ $order->reference() }}</a>: {{ $product->unit->amount($quantity) }} {{ $product->name }} still to be issued.</p>
            @else
                <div class="grid gap-3 sm:grid-cols-3">
                    <x-ui.field label="Make" name="productId" for="planProduct" help="Products with a bill of materials">
                        <select wire:model.live="productId" id="planProduct" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">Choose…</option>
                            @foreach ($products as $option)
                                <option value="{{ $option->id }}">{{ $option->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.field label="Quantity" name="quantity" for="planQuantity"><x-ui.input wire:model.live.debounce.400ms="quantity" id="planQuantity" type="number" min="0" step="any" /></x-ui.field>
                    <x-ui.field label="Due" name="dueOn" for="planDue" help="Optional"><x-ui.input wire:model="dueOn" id="planDue" type="date" /></x-ui.field>
                    @include('livewire.work-orders.partials.schedule-fields')
                </div>
            @endif
        </x-ui.card>

        @if ($problem)
            <p class="rounded-xl border border-danger/20 bg-danger-soft px-4 py-3 text-sm text-danger" role="alert">{{ $problem }}</p>
        @elseif ($rows === null)
            <x-ui.empty-state title="What will it take?" description="Choose a product and how many, and every part and material shows here with what is short." />
        @else
            @php($makes = collect($rows)->where('make', '>', 0))
            @php($buys = collect($rows)->where('buy', '>', 0))
            <x-ui.table stack :headers="['Part or material', 'Needed', 'In stock', 'Coming', 'For other orders', 'To do']" data-plan-rows>
                @foreach ($rows as $row)
                    @php($unit = $row['product']->unit)
                    <tr wire:key="plan-{{ $row['product']->id }}" data-plan-row="{{ $row['product']->id }}">
                        <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">@for ($i = 1; $i < $row['level']; $i++)<span class="hidden w-5 sm:inline-block"></span>@endfor{{ $row['product']->name }}</td>
                        <td data-label="Needed" class="px-4 py-2.5 text-sm text-ink">{{ $unit->groupedAmount($row['needed']) }}</td>
                        <td data-label="In stock" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit->groupedAmount($row['stock']) }}</td>
                        <td data-label="Coming" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit->groupedAmount(Quantity::add($row['on_order'], $row['making'])) }}</td>
                        <td data-label="For other orders" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit->groupedAmount($row['promised']) }}</td>
                        <td data-label="To do" class="px-4 py-2.5 text-sm">
                            @if ($row['make'] > 0)
                                <x-ui.badge variant="brand">Make {{ $unit->groupedAmount($row['make']) }}</x-ui.badge>
                            @elseif ($row['buy'] > 0)
                                <x-ui.badge variant="warning">Buy {{ $unit->groupedAmount($row['buy']) }}</x-ui.badge>
                            @else
                                <span class="text-ink-faint">Enough</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>

            <x-ui.error :messages="$errors->get('plan')" class="mt-3" />
            <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                <p class="max-w-xl text-sm text-ink-muted">{{ $buys->isNotEmpty() ? $buys->count().' to buy. '.($suggests ? 'Once planned they show on Purchase Suggestions, ready to order.' : 'Order them from your vendors.').' ' : '' }}Planning moves no stock: each order's materials leave when you issue them.</p>
                @if ($order === null || $makes->isNotEmpty())
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="plan" data-plan>{{ $order ? 'Plan '.$makes->count().' '.($makes->count() === 1 ? 'part' : 'parts') : ($makes->isEmpty() ? 'Plan this work order' : 'Plan '.($makes->count() + 1).' work orders') }}</x-ui.button>
                @endif
            </div>
        @endif
    </form>
</div>
