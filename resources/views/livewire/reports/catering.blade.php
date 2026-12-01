<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\CateringReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Event profit and loss (CateringReport). */
new #[Layout('layouts.app')] #[Title('Catering Events')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): CateringReport
    {
        return new CateringReport($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Catering Events';
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'totals' => $report->totals(),
            'headers' => $report->tableHeaders(),
            'rows' => $report->tableRows(forExcel: false),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Bill, food cost and profit for each event">Catering Events</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Profit" :value="'Rs '.number_format($totals['profit'], 2)" :sub="$totals['billedEvents'].' of '.$totals['events'].' events billed'" tone="brand" />
        <x-ui.stat label="Billed" :value="'Rs '.number_format($totals['billed'], 2)" />
        <x-ui.stat label="Food Cost" :value="'Rs '.number_format($totals['foodCost'], 2)" />
        <x-ui.stat label="Deposits Held" :value="'Rs '.number_format($totals['deposits'], 2)" sub="On events not billed yet" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No events in this period" empty-text="Pick another date range." data-report="catering" />
    <p class="mt-3 text-xs text-ink-faint">Food cost is what the ingredients taken at billing cost. Staff, transport and other costs of an event are expenses, not counted here.</p>
</div>
