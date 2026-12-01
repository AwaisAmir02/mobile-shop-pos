<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\AppointmentReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Bookings and walk-ins in a period (AppointmentReport). */
new #[Layout('layouts.app')] #[Title('Appointments')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): AppointmentReport
    {
        return new AppointmentReport($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Appointments';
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
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Served, no-shows and cancelled, by staff member">Appointments</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Appointments" :value="number_format($totals['total'])" :sub="$totals['walkIns'].' walk-ins'" tone="brand" />
        <x-ui.stat label="Served" :value="number_format($totals['completed'])" />
        <x-ui.stat label="No-shows" :value="number_format($totals['noShow'])" :sub="$totals['noShowRate'] !== null ? $totals['noShowRate'].'% of those that are over' : null" />
        <x-ui.stat label="Cancelled" :value="number_format($totals['cancelled'])" :sub="$totals['open'].' still open'" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No appointments in this period" empty-text="Pick another date range." data-report="appointments" />
</div>
