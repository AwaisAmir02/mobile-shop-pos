<?php

use App\ReportQueries\ManufacturingReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * A factory's production in a period (Company group P1, ManufacturingReport):
 * the cost sheet per product (started, rejected, good, yield, materials,
 * conversion and unit cost) and the materials production consumed.
 */
new #[Layout('layouts.app')] #[Title('Production Costs')] class extends Component
{
    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    public function with(): array
    {
        $report = new ManufacturingReport($this->from, $this->to);

        return [
            'sheet' => $report->costSheet(),
            'consumption' => $report->consumption(),
            'totals' => $report->totals(),
            'rejects' => $report->rejectsByReason(),
            'wip' => $report->workInProgress(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="What each product cost to make, and the materials it used">Production Costs</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Materials" :value="'Rs '.number_format($totals['materials'], 2)" :sub="$totals['runs'].' runs'" tone="brand" />
        <x-ui.stat label="Labour & overhead" :value="'Rs '.number_format($totals['conversion'], 2)" sub="Your conversion cost per unit, times units started" />
        <x-ui.stat label="Total production cost" :value="'Rs '.number_format($totals['total'], 2)" />
    </x-ui.stat-row>

    <h2 class="mb-2 mt-6 text-base font-bold text-ink">Cost sheet</h2>
    @if ($sheet === [])
        <x-ui.empty-state title="Nothing made in this period" description="Production runs are recorded on the Production screen." />
    @else
        <x-ui.table :headers="['Product', 'Started', 'Rejected', 'Good', 'Yield', 'Materials', 'Labour & overhead', 'Unit cost']" data-cost-sheet>
            @foreach ($sheet as $row)
                <tr>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['name'] }}<span class="block text-xs text-ink-faint">{{ $row['runs'] }} {{ $row['runs'] === 1 ? 'run' : 'runs' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['unit']->amount($row['started']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['unit']->amount($row['rejected']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['unit']->amount($row['good']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['yield'] !== null ? $row['yield'].'%' : '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['materials'], 2) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['conversion'], 2) }}</td>
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['unitCost'] !== null ? 'Rs '.number_format($row['unitCost'], 2) : '—' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <h2 class="mb-2 mt-6 text-base font-bold text-ink">Materials used</h2>
    @if ($consumption === [])
        <p class="text-sm text-ink-faint">No materials were taken by production in this period.</p>
    @else
        <x-ui.table :headers="['Material', 'Used', 'Cost']" data-consumption>
            @foreach ($consumption as $row)
                <tr>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['name'] }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['unit']->amount($row['quantity']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['cost'], 2) }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
    @if ($rejects !== [])
        <h2 class="mb-2 mt-6 text-base font-bold text-ink">Why units were rejected</h2>
        <x-ui.table :headers="['Reason', 'Rejected', 'Runs']" data-rejects-by-reason>
            @foreach ($rejects as $row)
                <tr>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['reason'] }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ \App\Support\Quantity::plain($row['quantity']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['runs'] }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    @if ($wip !== [])
        <h2 class="mb-2 mt-6 text-base font-bold text-ink">Work in progress now</h2>
        <x-ui.table :headers="['Work order', 'Making', 'With', 'Materials held']" data-work-in-progress>
            @foreach ($wip as $row)
                <tr>
                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('work-orders.show', $row['order']) }}" class="font-semibold text-link">{{ $row['order']->reference() }}</a></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['order']->product?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['order']->jobWorker?->name ?? 'In-house' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['held'], 2) }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
    <p class="mt-3 text-xs text-ink-faint">Materials are valued at what their batches cost. Rejected units don't come into stock, so the good ones carry the whole cost. Labour & overhead includes what job workers charged.</p>
</div>
