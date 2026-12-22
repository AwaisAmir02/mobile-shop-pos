<?php

use App\ReportQueries\DefectRates;
use App\Support\BatchExpiry;
use Carbon\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** Defect rates over a period: by supplier and product, and how often each reason came up. */
new #[Layout('layouts.app')] #[Title('Defect Rates')] class extends Component
{
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $today = BatchExpiry::today();
        $this->from = $this->from !== '' ? $this->from : Carbon::parse($today)->subDays(89)->toDateString();
        $this->to = $this->to !== '' ? $this->to : $today;
    }

    public function with(): array
    {
        $valid = fn (string $date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
        $report = new DefectRates($valid($this->from) ? $this->from : '1900-01-01', $valid($this->to) ? $this->to : BatchExpiry::today());

        return ['suppliers' => $report->bySupplier(), 'reasons' => $report->byReason()];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="From inspections on arrival and rejects in production">Defect Rates</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="quality" label="Quality sections" />

    <x-ui.filter-bar :active="0">
        <x-ui.date-range />
    </x-ui.filter-bar>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <h2 class="mb-2 text-sm font-semibold text-ink">By supplier</h2>
            @if ($suppliers === [])
                <x-ui.empty-state title="Nothing inspected on arrival" description="Inspections posted for goods that arrived in these dates show here." />
            @else
                <x-ui.table stack :headers="['Supplier', 'Product', 'Lots', 'Received', 'Failed', 'Rate']" data-supplier-rates>
                    @foreach ($suppliers as $i => $row)
                        @php($unit = $row['product']?->unit)
                        <tr wire:key="supplier-{{ $i }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['vendor']?->name ?? 'No supplier' }}</td>
                            <td data-label="Product" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['product']?->name }}</td>
                            <td data-label="Lots" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['lots'] }}</td>
                            <td data-label="Received" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit?->amount($row['received']) }}</td>
                            <td data-label="Failed" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit?->amount($row['rejected']) }}</td>
                            <td data-label="Rate" @class(['px-4 py-2.5 text-sm font-semibold', 'text-danger' => $row['rate'] > 0, 'text-ink-faint' => $row['rate'] == 0])>{{ number_format($row['rate'], 1) }}%</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <div>
            <h2 class="mb-2 text-sm font-semibold text-ink">How often each reason came up</h2>
            @if ($reasons === [])
                <x-ui.empty-state title="No rejects" description="Goods failed on arrival and units rejected in production show here." />
            @else
                <x-ui.table stack :headers="['Reason', 'On arrival', 'In production']" data-reason-rates>
                    @foreach ($reasons as $row)
                        <tr wire:key="reason-{{ $row['reason']->value }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['reason']->label() }}</td>
                            <td data-label="On arrival" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['incoming'] }}</td>
                            <td data-label="In production" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['production'] }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>
    </div>
</div>
