<?php

use App\Enums\StockTransferStatus;
use App\Models\StockTransfer;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Stock moved between branches (Round B, B2): the transfers out of or into the
 * branch being looked at, every one on "All branches". Only a shop keeping
 * stock per branch with more than one branch has any to make.
 */
new #[Layout('layouts.app')] #[Title('Stock Transfers')] class extends Component
{
    #[Url(except: 'open')]
    public string $status = 'open';

    public function with(): array
    {
        $shopId = (int) Auth::user()->shop_id;
        $ready = (bool) Auth::user()->shop?->branch_stock_enabled && BranchContext::current()->hasMultipleBranches($shopId);

        return [
            'ready' => $ready,
            'transfers' => StockTransfer::query()
                ->inCurrentBranch()
                ->with(['fromBranch', 'toBranch', 'lines'])
                ->when($this->status === 'open', fn ($q) => $q->whereIn('status', [StockTransferStatus::Draft->value, StockTransferStatus::Sent->value]))
                ->when(! in_array($this->status, ['open', 'all'], true), fn ($q) => $q->where('status', $this->status))
                ->latest('id')
                ->limit(300)
                ->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Stock sent from one branch to another. On its way it can't be sold at either.">Stock Transfers</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="stock" />

    @if (! $ready)
        <x-ui.empty-state title="Transfers need stock kept per branch" description="This shop keeps one stock for all its branches, so there is nothing to move between them. Once stock is kept per branch, each branch sells its own and transfers move it." />
    @else
        <x-ui.filter-bar :active="$status !== 'open' ? 1 : 0">
            <x-ui.field label="Status" for="transferStatus" class="w-full sm:w-44">
                <x-ui.select wire:model.live="status" id="transferStatus">
                    <option value="open">Draft or on its way</option>
                    <option value="{{ StockTransferStatus::Draft->value }}">Draft</option>
                    <option value="{{ StockTransferStatus::Sent->value }}">On its way</option>
                    <option value="{{ StockTransferStatus::Received->value }}">Received</option>
                    <option value="{{ StockTransferStatus::Cancelled->value }}">Cancelled</option>
                    <option value="all">All</option>
                </x-ui.select>
            </x-ui.field>
            <x-slot:actions>
                <x-ui.button href="{{ route('stock-transfers.create') }}" wire:navigate class="shrink-0" data-new-transfer>New Transfer</x-ui.button>
            </x-slot:actions>
        </x-ui.filter-bar>

        @if ($transfers->isEmpty())
            <x-ui.empty-state title="No transfers here" description="Make a transfer to send stock from one branch to another. It leaves the sending branch when sent and joins the other when received." />
        @else
            <x-ui.table stack :headers="['Transfer', 'From', 'To', 'Items', 'Status']">
                @foreach ($transfers as $transfer)
                    <x-ui.table-row wire:key="transfer-{{ $transfer->id }}" data-transfer="{{ $transfer->id }}">
                        <x-ui.table-cell primary>
                            <a href="{{ route('stock-transfers.show', $transfer) }}" wire:navigate class="font-semibold text-link hover:underline">{{ $transfer->reference() }}</a>
                            <span class="block text-xs text-ink-faint">{{ ($transfer->sent_on ?? $transfer->created_at)->format('d M Y') }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="From">{{ $transfer->fromBranch?->name }}</x-ui.table-cell>
                        <x-ui.table-cell label="To">{{ $transfer->toBranch?->name }}</x-ui.table-cell>
                        <x-ui.table-cell label="Items">{{ $transfer->lines->count() === 1 ? $transfer->lines->first()->product_name.' × '.$transfer->lines->first()->quantityLabel() : $transfer->lines->count().' products' }}</x-ui.table-cell>
                        <x-ui.table-cell label="Status"><x-ui.badge :variant="$transfer->status->badge()">{{ $transfer->status->label() }}</x-ui.badge></x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
        @endif
    @endif
</div>
