<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\CourierReport;
use App\Support\BatchExpiry;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** A courier's finished parcels, by day, shipper, city or rider (CourierReport). */
new #[Layout('layouts.app')] #[Title('Parcel Report')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';
    public string $by = 'day';

    public function mount(): void
    {
        $this->to = BatchExpiry::today();
        $this->from = substr($this->to, 0, 8).'01';
    }

    protected function report(): CourierReport
    {
        return new CourierReport($this->by, $this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Parcel Report';
    }

    public function with(): array
    {
        $report = $this->report();

        return ['totals' => $report->totals(), 'headers' => $report->tableHeaders(), 'rows' => $report->tableRows(forExcel: false)];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Delivered, returned, cash collected and what you charged">Parcel Report</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />
        <select wire:model.live="by" aria-label="Show by" class="rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            @foreach (CourierReport::BY as $key => $label)<option value="{{ $key }}">By {{ strtolower($label) }}</option>@endforeach
        </select>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Delivered" :value="number_format($totals['delivered'])" :sub="$totals['rate'] === null ? '' : $totals['rate'].'% of '.($by === 'rider' ? 'tries' : 'finished parcels')" tone="brand" />
        <x-ui.stat :label="$by === 'rider' ? 'Not Delivered' : 'Returned'" :value="number_format($totals['failed'])" />
        <x-ui.stat label="COD Collected" :value="'Rs '.number_format($totals['cod'], 2)" />
        @if ($by !== 'rider')<x-ui.stat label="Charges" :value="'Rs '.number_format($totals['charges'], 2)" sub="Before sales tax" />@endif
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No finished parcels in this period" empty-text="Pick another date range." data-report="courier" />
    <p class="mt-3 text-xs text-ink-faint">{{ $by === 'rider' ? 'Every try on a run sheet counts, so a parcel tried twice is here twice. Parcels collected at your office or sent with a partner courier are not a rider\'s.' : 'Counted on the day a parcel was delivered or handed back. Charges reach Profit when they are billed, on a payout or an invoice.' }}</p>
</div>
