<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\JobCardReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Job cards received in a period (JobCardReport). */
new #[Layout('layouts.app')] #[Title('Job Cards')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): JobCardReport
    {
        return new JobCardReport($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Job Cards';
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
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Units received in the period and where they stand">Job Cards</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Received" :value="number_format($totals['received'])" :sub="$totals['delivered'].' delivered, '.$totals['cancelled'].' cancelled'" tone="brand" />
        <x-ui.stat label="In the Workshop" :value="number_format($totals['open'])" :sub="$totals['ready'].' ready to collect'" />
        <x-ui.stat label="Overdue" :value="number_format($totals['overdue'])" sub="Past the promised date" />
        <x-ui.stat label="Parts" :value="'Rs '.number_format($totals['parts'], 2)" :sub="'Labour Rs '.number_format($totals['labour'], 2)" />
        <x-ui.stat label="Turnaround" :value="$totals['avgDays'] !== null ? $totals['avgDays'].' days' : '—'" sub="Received to delivered, on average" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No job cards received in this period" empty-text="Pick another date range." data-report="job-cards" />
</div>
