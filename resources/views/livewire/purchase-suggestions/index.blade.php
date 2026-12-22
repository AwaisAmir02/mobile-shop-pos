<?php

use App\Actions\PurchaseSuggestions;
use App\Enums\CompanyTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\Vendor;
use App\Support\PurchaseSuggestion;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Purchase suggestions (SharedTool::PurchaseSuggestions, App\Actions\PurchaseSuggestions):
 * what to buy next, grouped by the vendor it's bought from. Ordering opens the usual
 * New Purchase Order form filled in, where it is checked and saved like any order.
 * Reorder levels and usual vendors are set here or on the product form.
 */
new #[Layout('layouts.app')] #[Title('Purchase Suggestions')] class extends Component
{
    use Toasts;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** '' every vendor, 'none' the ones with no vendor yet, else a vendor id. */
    #[Url(except: '')]
    public string $vendor = '';

    public ?int $editingId = null;
    public string $reorderLevel = '';
    public string $reorderUpTo = '';
    public string $usualVendorId = '';

    public function openReorder(int $productId): void
    {
        abort_unless(Auth::user()->hasAccessTo('products'), 403);

        $product = Product::query()->findOrFail($productId);
        $this->editingId = $product->id;
        $this->reorderLevel = $product->reorder_level !== null ? (string) $product->reorder_level : '';
        $this->reorderUpTo = $product->reorder_up_to !== null ? (string) $product->reorder_up_to : '';
        $this->usualVendorId = (string) ($product->usual_vendor_id ?? '');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'reorder-form');
    }

    public function saveReorder(): void
    {
        abort_unless(Auth::user()->hasAccessTo('products'), 403);
        $this->resetErrorBag();

        $product = Product::query()->findOrFail($this->editingId);
        $upTo = Auth::user()->shop->usesTool(CompanyTool::Warehouse) ? $this->reorderUpTo : $product->reorder_up_to;
        PurchaseSuggestions::setReorder($product, $this->reorderLevel, $this->usualVendorId, $upTo);

        $this->editingId = null;
        $this->dispatch('close-modal', name: 'reorder-form');
        $this->toastSuccess('Saved.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $search = mb_strtolower(trim($this->search));

        $suggestions = PurchaseSuggestions::for($shop)
            ->when($search !== '', fn ($rows) => $rows->filter(fn (PurchaseSuggestion $row) => str_contains(mb_strtolower($row->product->name), $search)
                || str_contains(mb_strtolower((string) $row->product->barcode), $search)))
            ->when($this->vendor === 'none', fn ($rows) => $rows->filter(fn (PurchaseSuggestion $row) => $row->vendor === null))
            ->when(ctype_digit($this->vendor), fn ($rows) => $rows->filter(fn (PurchaseSuggestion $row) => $row->vendor?->id === (int) $this->vendor));

        return [
            'topsUp' => Auth::user()->shop->usesTool(CompanyTool::Warehouse),
            'groups' => $suggestions->groupBy(fn (PurchaseSuggestion $row) => $row->vendor?->id ?? 0),
            'count' => $suggestions->count(),
            'shortCount' => $suggestions->filter->isShort()->count(),
            'vendors' => Vendor::query()->orderBy('name')->get(['id', 'name']),
            'canOrder' => (bool) $shop->purchase_orders_enabled && Auth::user()->hasAccessTo('purchase-orders'),
            'ordersOnPlan' => (bool) $shop->purchase_orders_enabled,
            'canStockIn' => Auth::user()->hasAccessTo('stock-ins'),
            'canEdit' => Auth::user()->hasAccessTo('products'),
            'editing' => $this->editingId ? Product::query()->find($this->editingId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Low stock and what open orders still need, less what's already on order">Purchase Suggestions</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <p class="text-sm text-ink-muted" data-suggestion-count>
            {{ $count }} {{ \Illuminate\Support\Str::plural('product', $count) }} to buy @if ($shortCount)· <span class="font-semibold text-danger">{{ $shortCount }} short for open orders</span>@endif
        </p>
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Product or barcode" aria-label="Search suggestions" class="w-56" />
            <select wire:model.live="vendor" aria-label="Vendor" class="block rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" data-vendor-filter>
                <option value="">Every vendor</option>
                <option value="none">No vendor yet</option>
                @foreach ($vendors as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @if (! $ordersOnPlan)
        <x-ui.note data-no-purchase-orders>Purchase orders aren't on your plan, so buy these as usual and record them on Stock In. Each one leaves this list once its stock is in.</x-ui.note>
    @endif

    @if ($groups->isEmpty())
        <x-ui.empty-state title="Nothing to buy right now" description="Products show here when their stock, with what's on order, falls to their reorder level, or when booked orders, catering events or work orders need more than you have." />
    @else
        <div class="space-y-6">
            @foreach ($groups as $vendorId => $rows)
                @php($groupVendor = $rows->first()->vendor)
                @php($groupTotal = $rows->sum(fn ($row) => $row->estimate() ?? 0))
                <x-ui.card :title="$groupVendor?->name ?? 'No vendor yet'" :description="$rows->count().' '.\Illuminate\Support\Str::plural('product', $rows->count()).($groupTotal > 0 ? ' · about Rs '.number_format($groupTotal, 0) : '')" :padding="false" wire:key="suggest-vendor-{{ $vendorId }}" data-suggestion-group="{{ $vendorId }}">
                    @if ($canOrder)
                        <x-slot:actions>
                            <x-ui.button size="sm" href="{{ route('purchase-orders.create', array_filter(['suggested' => $rows->map(fn ($row) => $row->product->id)->implode(','), 'vendor' => $groupVendor?->id])) }}" wire:navigate data-order-group="{{ $vendorId }}">{{ $groupVendor ? 'Order all from '.$groupVendor->name : 'Order all' }}</x-ui.button>
                        </x-slot:actions>
                    @endif

                    <x-ui.table :headers="['Product', 'In stock', 'On order', 'Needed for', 'Reorder level', 'Suggested', '']">
                        @foreach ($rows as $row)
                            @php($unit = $row->product->unit)
                            <tr wire:key="suggest-{{ $row->product->id }}" data-suggestion="{{ $row->product->id }}">
                                <td class="px-4 py-2.5 text-sm font-semibold text-ink">
                                    {{ $row->product->name }}
                                    @if ($row->vendor && ! $row->vendorIsUsual)
                                        <span class="block text-xs font-normal text-ink-faint">Last bought from {{ $row->vendor->name }}</span>
                                    @endif
                                </td>
                                <td @class(['px-4 py-2.5 text-sm', 'text-danger font-semibold' => Quantity::compare($row->stock, 0) <= 0, 'text-ink' => Quantity::compare($row->stock, 0) > 0])>{{ $unit->groupedAmount($row->stock) }}</td>
                                <td class="px-4 py-2.5 text-sm text-ink-muted">{{ Quantity::compare($row->onOrder, 0) > 0 ? $unit->groupedAmount($row->onOrder) : '—' }}</td>
                                <td class="px-4 py-2.5 text-sm text-ink-muted" data-needs>
                                    @forelse ($row->needs as $need)
                                        <span class="block"><a href="{{ $need['url'] }}" class="font-semibold text-link" wire:navigate>{{ $need['reference'] }}</a> {{ $need['kind'] }}: {{ $unit->groupedAmount($need['quantity']) }}</span>
                                    @empty
                                        —
                                    @endforelse
                                    @if ($row->isShort())
                                        <span class="block text-xs font-semibold text-danger" data-short>Short for these orders</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit->groupedAmount($row->level) }}@unless ($row->levelIsSet)<span class="block text-xs text-ink-faint">Not set</span>@endunless</td>
                                <td class="px-4 py-2.5 text-sm font-bold text-ink" data-suggested="{{ $row->suggested }}">{{ $unit->groupedAmount($row->suggested) }}@if ($row->estimate() !== null)<span class="block text-xs font-normal text-ink-faint">about Rs {{ number_format($row->estimate(), 0) }}</span>@endif</td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-right text-sm">
                                    @if ($canEdit)
                                        <x-ui.button size="sm" variant="ghost" wire:click="openReorder({{ $row->product->id }})" data-set-reorder="{{ $row->product->id }}">Set level</x-ui.button>
                                    @endif
                                    @if ($canOrder)
                                        <x-ui.button size="sm" variant="secondary" href="{{ route('purchase-orders.create', array_filter(['suggested' => $row->product->id, 'vendor' => $row->vendor?->id])) }}" wire:navigate data-order="{{ $row->product->id }}">Order</x-ui.button>
                                    @elseif ($canStockIn)
                                        <x-ui.button size="sm" variant="secondary" href="{{ route('stock-ins.index') }}" wire:navigate>Stock In</x-ui.button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.card>
            @endforeach
        </div>
    @endif

    @if ($canEdit)
        <x-ui.modal name="reorder-form" max-width="md">
            <form wire:submit="saveReorder" class="space-y-4 p-6" data-reorder-form>
                <h2 class="text-lg font-bold text-ink">{{ $editing?->name }}</h2>
                <x-ui.field :label="$editing?->unit->allowsDecimals() ? 'Reorder level ('.$editing->unit->symbol().')' : 'Reorder level'" name="reorderLevel" for="reorderLevel" help="Suggested for buying at or below this, topped up to twice it. Blank uses {{ \App\Models\Product::LOW_STOCK_THRESHOLD }}; 0 only when orders need it.">
                    <x-ui.input wire:model="reorderLevel" id="reorderLevel" type="number" min="0" :step="$editing?->unit->inputStep() ?? '1'" />
                </x-ui.field>
                @if ($topsUp)
                    <x-ui.field label="Top up to" name="reorderUpTo" for="reorderUpTo" help="Optional: what a suggestion fills it up to. Blank is twice the reorder level.">
                        <x-ui.input wire:model="reorderUpTo" id="reorderUpTo" type="number" min="0" :step="$editing?->unit->inputStep() ?? '1'" />
                    </x-ui.field>
                @endif
                <x-ui.field label="Usual vendor" name="usualVendorId" for="usualVendorId" help="Blank uses whoever it was last bought from">
                    <select wire:model="usualVendorId" id="usualVendorId" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Last bought from</option>
                        @foreach ($vendors as $option)
                            <option value="{{ $option->id }}">{{ $option->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'reorder-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
