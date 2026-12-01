<?php

use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\PromotionReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** What each promotion did in a period (PromotionReport). */
new #[Layout('layouts.app')] #[Title('Promotions')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): PromotionReport
    {
        return new PromotionReport($this->from, $this->to);
    }

    protected function reportTitle(): string
    {
        return 'Promotions';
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
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="What each promotion sold and took off">Promotions</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Discount Given" :value="'Rs '.number_format($totals['discount'], 2)" tone="brand" />
        <x-ui.stat label="Sales on Promotion" :value="'Rs '.number_format($totals['sales'], 2)" :sub="$totals['invoices'].' invoices'" />
    </x-ui.stat-row>

    <x-reports.table :headers="$headers" :rows="$rows" empty="No promotions used in this period" empty-text="Pick another date range, or add a promotion on the Promotions screen." data-report="promotions" />
</div>
