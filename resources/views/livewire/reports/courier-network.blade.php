<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\CourierNetworkReport;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** How a courier network's branches and routes are doing (CourierNetworkReport). Head office only. */
new #[Layout('layouts.app')] #[Title('Network Report')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';
    public string $by = 'branch';

    public function mount(): void
    {
        $this->to = BatchExpiry::today();
        $this->from = substr($this->to, 0, 8).'01';
    }

    protected function report(): CourierNetworkReport
    {
        return new CourierNetworkReport(Auth::user()->shop_id, $this->by, $this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Network Report';
    }

    public function with(): array
    {
        $report = $this->report();

        return ['headers' => $report->tableHeaders(), 'rows' => $report->tableRows(forExcel: false)];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="How each branch and route is doing">Network Report</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />
        <select wire:model.live="by" aria-label="Show by" class="rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            @foreach (CourierNetworkReport::BY as $key => $label)<option value="{{ $key }}">By {{ strtolower($label) }}</option>@endforeach
        </select>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-reports.table :headers="$headers" :rows="$rows" :empty="$by === 'route' ? 'No trips in this period' : 'Nothing in this period'" empty-text="Pick another date range." data-report="courier-network" />
    <p class="mt-3 text-xs text-ink-faint">{{ $by === 'route' ? 'Trips that left in the period. Missing Now counts parcels nobody has scanned since.' : 'Booked counts at the branch that booked it. Delivered and returned count at the branch that delivers there, partner couriers included. The last three columns are as of now, whatever the dates.' }}</p>
</div>
