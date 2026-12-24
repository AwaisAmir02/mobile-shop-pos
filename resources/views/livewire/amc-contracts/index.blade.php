<?php

use App\Enums\RecordStatus;
use App\Models\AmcContract;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Maintenance contracts (AMC): every contract, filtered by where it stands
 * (running, ending within 30 days, not billed yet, ended), and found by
 * customer, unit or contract number.
 */
new #[Layout('layouts.app')] #[Title('Maintenance Contracts')] class extends Component
{
    use WithPagination;

    #[Url(except: 'running')]
    public string $filter = 'running';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilter(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $today = now('Asia/Karachi')->toDateString();
        $search = trim($this->search);
        $live = fn ($q) => $q->where('status', RecordStatus::Active->value);

        $contracts = AmcContract::query()->with('customer:id,name,phone')->withVisitsUsed()
            ->when($this->filter === 'running', fn ($q) => $live($q)->whereNotNull('sale_id')->where('ends_on', '>=', $today))
            ->when($this->filter === 'ending', fn ($q) => $live($q)->whereNotNull('sale_id')
                ->whereBetween('ends_on', [$today, now('Asia/Karachi')->addDays(30)->toDateString()]))
            ->when($this->filter === 'not_billed', fn ($q) => $live($q)->whereNull('sale_id'))
            ->when($this->filter === 'ended', fn ($q) => $q->where(fn ($q) => $q->where('ends_on', '<', $today)
                ->orWhere('status', RecordStatus::Cancelled->value)))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('customer', fn ($c) => $c->where('name', 'like', '%'.$search.'%')->orWhere('phone', 'like', '%'.$search.'%'))
                ->orWhere('unit_label', 'like', '%'.$search.'%')->orWhere('unit_details', 'like', '%'.$search.'%')
                ->orWhere('id', (int) ltrim(preg_replace('/^AMC-/i', '', $search), '0'))))
            ->orderBy('ends_on')->orderBy('id')
            ->paginate(25);

        return ['contracts' => $contracts];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Annual maintenance: a unit's visits paid for upfront">Maintenance Contracts</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2">
        @foreach (['running' => 'Running', 'ending' => 'Ending in 30 days', 'not_billed' => 'Not billed', 'ended' => 'Ended', 'all' => 'All'] as $value => $label)
            <button type="button" wire:click="$set('filter', '{{ $value }}')" @class(['rounded-full border px-3 py-1.5 text-sm font-semibold',
                'border-link bg-primary-soft text-link' => $filter === $value, 'border-line text-ink-muted hover:border-line-strong' => $filter !== $value])>{{ $label }}</button>
        @endforeach
        <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Customer, unit, serial, AMC no." class="w-64" aria-label="Search contracts" />
        <x-ui.button href="{{ route('amc-contracts.create') }}" class="ml-auto" data-new-amc>New Contract</x-ui.button>
    </div>

    @if ($contracts->isEmpty())
        <x-ui.empty-state title="No contracts here" description="Sell a contract when a customer wants their AC, generator or machine looked after for the year." />
    @else
        <x-ui.table :headers="['Contract', 'Customer', 'Unit', 'Period', 'Visits', 'Status', 'Price']" data-amc-list>
            @foreach ($contracts as $contract)
                @php($standing = $contract->standing())
                <tr wire:key="amc-{{ $contract->id }}">
                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('amc-contracts.show', $contract) }}"
                        class="font-semibold text-link hover:underline" wire:navigate>{{ $contract->number() }}</a></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $contract->customer?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $contract->unitLine() }}</td>
                    <td class="px-4 py-2.5 text-sm whitespace-nowrap text-ink-muted">{{ $contract->starts_on->format('d M y') }} to {{ $contract->ends_on->format('d M y') }}</td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $contract->visitsUsed() }}{{ $contract->visits_included ? ' of '.$contract->visits_included : '' }}</td>
                    <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$standing->variant()">{{ $standing->label() }}</x-ui.badge></td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">Rs {{ number_format((float) $contract->price, 0) }}</td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $contracts->links() }}</div>
    @endif
</div>
