<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\ClientVisitsSummary;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Client visits across the shop (ClientVisitsSummary); one client's history stays on their page. */
new #[Layout('layouts.app')] #[Title('Client Visits')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): ClientVisitsSummary
    {
        return new ClientVisitsSummary($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Client Visits';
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
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Who came in, how often, and what they spent on services">Client Visits</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Clients" :value="number_format($totals['clients'])" tone="brand" />
        <x-ui.stat label="Visits" :value="number_format($totals['visits'])" />
        <x-ui.stat label="Spent on Services" :value="'Rs '.number_format($totals['spend'], 2)" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No client visits in this period" empty-text="A visit is a day a named client had a service on a bill or checked in." data-report="client-visits" />
    <p class="mt-3 text-xs text-ink-faint">A visit is a day with a service, membership or package session on the client's bill, or a check-in. Walk-in bills with no client aren't counted.</p>
</div>
