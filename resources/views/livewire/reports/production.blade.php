<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\ProductionReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Production yield in a period (ProductionReport). */
new #[Layout('layouts.app')] #[Title('Production')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): ProductionReport
    {
        return new ProductionReport($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Production';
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
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="What was made, what it cost, and where it went">Production</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Ingredient Cost" :value="'Rs '.number_format($totals['cost'], 2)" :sub="$totals['runs'].' runs'" tone="brand" />
        <x-ui.stat label="Shortfall" :value="'Rs '.number_format($totals['shortfall'], 2)" sub="What recipes wanted but stock didn't hold" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="Nothing made in this period" empty-text="Production runs are recorded on the Production screen." data-report="production" />
    <p class="mt-3 text-xs text-ink-faint">Sold or used is what was made less what is still on the shelf and what was written off.</p>
</div>
