<?php

use App\Actions\TaxInvoices;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\ReportQueries\SalesTaxRegister;
use App\Services\TableExportService;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sales tax register (App\ReportQueries\SalesTaxRegister): every sales
 * tax invoice of the period line by line, with the buyer's numbers, HS code,
 * value excluding tax and the tax, to file the return's sales annex from.
 */
new #[Layout('layouts.app')] #[Title('Sales Tax Register')] class extends Component
{
    use GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): SalesTaxRegister
    {
        return new SalesTaxRegister($this->from, $this->to);
    }

    public function with(): array
    {
        $report = $this->report();

        return ['rows' => $report->rows(), 'totals' => $report->totals()];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdf('Sales Tax Register', Auth::user()->shop, $report->filtersSummary(), $report->tableHeaders(),
            $report->tableRows(forExcel: false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcel('Sales Tax Register', Auth::user()->shop, $report->filtersSummary(), $report->tableHeaders(),
            $report->tableRows(forExcel: true), $report->columnTypes()));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports">Sales Tax Register</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />
        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Tax Invoices" :value="(string) $totals['invoices']" :sub="$totals['cancelled'] > 0 ? $totals['cancelled'].' cancelled, not counted' : null" tone="brand" />
        <x-ui.stat label="Value excl. Tax" :value="'Rs '.number_format($totals['value'], 2)" />
        <x-ui.stat label="Sales Tax" :value="'Rs '.number_format($totals['tax'], 2)" />
    </x-ui.stat-row>

    <x-ui.alert variant="info" class="mb-4" data-register-note>
        Your own record of the tax on your bills, to file your return from. Bills are sent to FBR or a provincial tax department only when you have connected one in Settings &rsaquo; Integrations.
    </x-ui.alert>

    @if ($rows->isEmpty())
        <x-ui.empty-state title="No sales tax invoices in this period" description="A bill with sales tax on it appears here with its tax invoice number." />
    @else
        <x-ui.table stack :headers="['Tax invoice', 'Buyer', 'Item', 'Value excl. tax', 'Sales tax', '']" data-tax-register>
            @foreach ($rows as $row)
                <x-ui.table-row wire:key="tr-{{ $row['item']->id }}" @class(['opacity-60' => $row['sale']->isCancelled()])>
                    <x-ui.table-cell primary>
                        <span class="font-semibold text-ink">{{ TaxInvoices::number($row['sale']) }}</span>
                        <span class="block text-xs text-ink-faint">
                            <a href="{{ route('sales.show', $row['sale']) }}" wire:navigate class="hover:text-link">{{ $row['sale']->invoiceNumber() }}</a>
                            · {{ $row['sale']->created_at->format('d M Y') }}{{ $row['sale']->isCancelled() ? ' · cancelled' : '' }}
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Buyer">
                        {{ $row['sale']->customer ? ($row['sale']->customer->business_name ?: $row['sale']->customer->name) : 'Walk-in' }}
                        <span class="block text-xs text-ink-faint">{{ SalesTaxRegister::buyerNumber($row['sale']) ?? 'Unregistered' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Item">
                        {{ $row['item']->product_name }}
                        <span class="block text-xs text-ink-faint">
                            {{ Quantity::plain($row['item']->quantity) }}{{ $row['item']->product?->hs_code ? ' · HS '.$row['item']->product->hs_code : '' }}
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Value excl. tax" class="tabular-nums">Rs {{ number_format($row['taxable_value'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Sales tax" class="tabular-nums">Rs {{ number_format($row['tax_amount'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="">{{ $row['sale']->tax_rate !== null ? rtrim(rtrim(number_format((float) $row['sale']->tax_rate, 2), '0'), '.').'%' : '' }}</x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
    @endif
</div>
