<?php

use App\Actions\Bins;
use App\Actions\StockCounts;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\StockCount;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Stock counts: the ones under way and done, and starting a new one at the branch being worked in. */
new #[Layout('layouts.app')] #[Title('Stock Counts')] class extends Component
{
    use Toasts;

    public bool $blind = false;
    public string $scope = 'all';

    /** @var list<string> */
    public array $productIds = [];

    public string $addProductId = '';
    public string $note = '';

    public function updatedAddProductId(): void
    {
        if ($this->addProductId !== '' && ! in_array($this->addProductId, $this->productIds, true)) {
            $this->productIds[] = $this->addProductId;
        }

        $this->addProductId = '';
    }

    public function dropProduct(string $id): void
    {
        $this->productIds = array_values(array_diff($this->productIds, [$id]));
    }

    public function start(): void
    {
        $this->resetErrorBag();
        $shopId = Auth::user()->shop_id;
        $chosen = $this->scope === 'chosen' ? array_map('intval', $this->productIds) : null;

        if ($chosen === []) {
            $this->addError('productIds', 'Add the products to count.');

            return;
        }

        $count = StockCounts::start($shopId, Bins::workingBranchId($shopId), $this->blind, $chosen, $this->note, Auth::id());
        $this->redirectRoute('warehouse.count', $count, navigate: true);
    }

    public function with(): array
    {
        return [
            'counts' => StockCount::query()->with('branch')->withCount('lines')->latest('id')->limit(100)->get(),
            'products' => $this->scope === 'chosen' ? Product::query()->whereNull('archived_at')->where('type', '!=', 'sim')->orderBy('name')->limit(1000)->get(['id', 'name']) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Count what is on the shelves and set the records right">Stock Counts</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="warehouse" label="Warehouse sections" />

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($counts->isEmpty())
                <x-ui.empty-state title="No counts yet" description="Start one: it lists what the records say is here, bin by bin, for someone to count." />
            @else
                <x-ui.table stack :headers="['Count', 'Branch', 'Lines', 'Status']" data-counts>
                    @foreach ($counts as $count)
                        <tr wire:key="count-{{ $count->id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold">
                                <a href="{{ route('warehouse.count', $count) }}" wire:navigate class="text-link hover:underline">{{ $count->reference() }}</a>
                                <span class="block text-xs font-normal text-ink-faint">{{ $count->created_at->copy()->timezone('Asia/Karachi')->format('d M Y') }}{{ $count->blind ? ' · blind' : '' }}</span>
                            </td>
                            <td data-label="Branch" class="px-4 py-2.5 text-sm text-ink-muted">{{ $count->branch?->name }}</td>
                            <td data-label="Lines" class="px-4 py-2.5 text-sm text-ink-muted">{{ $count->lines_count }}</td>
                            <td data-label="Status" class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$count->status->variant()">{{ $count->status->label() }}</x-ui.badge></td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Start a count">
            <form wire:submit="start" class="space-y-3 p-4" data-start-count>
                <x-ui.segmented name="scope" wire:model.live="scope" :options="['all' => 'Everything here', 'chosen' => 'Chosen products']" label="What to count" />
                @if ($scope === 'chosen')
                    <x-ui.field label="Add a product" name="productIds" for="countAdd">
                        <x-ui.select wire:model.live="addProductId" id="countAdd">
                            <option value="">Choose…</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <ul class="space-y-1 text-sm" data-count-products>
                        @foreach ($products->whereIn('id', array_map('intval', $productIds)) as $product)
                            <li class="flex items-center justify-between gap-2" wire:key="chosen-{{ $product->id }}">{{ $product->name }}<button type="button" wire:click="dropProduct('{{ $product->id }}')" class="text-xs text-ink-faint hover:text-danger">Remove</button></li>
                        @endforeach
                    </ul>
                @endif
                <x-ui.checkbox wire:model="blind" label="Blind count: counters don't see what the records say" />
                <x-ui.field label="Note" name="note" for="countNote" help="Optional"><x-ui.input wire:model="note" id="countNote" maxlength="255" /></x-ui.field>
                <x-ui.button type="submit">Start count</x-ui.button>
            </form>
        </x-ui.card>
    </div>
</div>
