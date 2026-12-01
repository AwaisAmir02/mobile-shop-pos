<?php

use App\Enums\RecordStatus;
use App\Enums\SalePaymentMethod;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\SaleReturn;
use App\ReportQueries\SalesReturnReport;
use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Sales Returns')] class extends Component
{
    use GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';
    public string $customerId = '';
    public string $refundMethod = '';
    public string $status = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): SalesReturnReport
    {
        return new SalesReturnReport($this->from, $this->to, $this->customerId, $this->refundMethod, $this->status === RecordStatus::Cancelled->value);
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'returns' => $report->returns(),
            'totals' => $report->totals(),
            'customers' => Customer::query()->whereIn('id', SaleReturn::query()->whereNotNull('customer_id')->select('customer_id'))->orderBy('name')->get(['id', 'name']),
            'methods' => SaleReturn::query()->whereNotNull('refund_method')->distinct()->pluck('refund_method')
                ->map(fn ($m) => $m instanceof SalePaymentMethod ? $m : SalePaymentMethod::tryFrom((string) $m))->filter()->unique()->values(),
        ];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdf('Sales Returns', Auth::user()->shop->name, $report->filtersSummary(), $report->tableHeaders(), $report->tableRows(forExcel: false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcel('Sales Returns', Auth::user()->shop->name, $report->filtersSummary(), $report->tableHeaders(), $report->tableRows(forExcel: true), $report->columnTypes()));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports">Sales Returns</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to) + (int) filled($customerId) + (int) filled($refundMethod) + (int) filled($status)">
        <x-ui.date-range />

        <x-ui.field label="Customer" name="customerId" for="customerId" class="w-full sm:w-48">
            <x-ui.select wire:model.live="customerId" id="customerId">
                <option value="">All customers</option>
                @foreach ($customers as $customer)
                    <option value="{{ $customer->id }}">{{ $customer->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Cash refunded by" name="refundMethod" for="refundMethod" class="w-full sm:w-40">
            <x-ui.select wire:model.live="refundMethod" id="refundMethod">
                <option value="">Any</option>
                @foreach ($methods as $method)
                    <option value="{{ $method->value }}">{{ $method->label() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Status" name="status" for="status" class="w-full sm:w-40">
            <x-ui.select wire:model.live="status" id="status">
                <option value="">Active</option>
                <option value="{{ \App\Enums\RecordStatus::Cancelled->value }}">Cancelled</option>
            </x-ui.select>
        </x-ui.field>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Returned" :value="'Rs '.number_format($totals['value'], 2)" :sub="$totals['count'].' '.\Illuminate\Support\Str::plural('return', $totals['count'])" tone="brand" />
        <x-ui.stat label="Cash Refunded" :value="'Rs '.number_format($totals['cash'], 2)" />
        <x-ui.stat label="Store Credit" :value="'Rs '.number_format($totals['credit'], 2)" />
        <x-ui.stat label="Exchanged" :value="'Rs '.number_format($totals['exchange'], 2)" />
        <x-ui.stat label="Off Dues" :value="'Rs '.number_format($totals['dueReduction'], 2)" sub="Taken off what the customer owed" />
        <x-ui.stat label="Back in Stock" :value="'Rs '.number_format($totals['restocked'], 2)" :sub="'Written off Rs '.number_format($totals['writtenOff'], 2)" />
    </x-ui.stat-row>

    @if ($returns->isEmpty())
        <x-ui.empty-state title="No returns in this period" description="Returns are taken from a sale's page. Pick another date range to see older ones." />
    @else
        <x-ui.table stack :headers="['Return', 'Date', 'Customer', 'Value', 'Settled', 'Stock', 'Reason']" data-sales-returns>
            @foreach ($returns as $return)
                <x-ui.table-row wire:key="return-{{ $return->id }}" data-return="{{ $return->id }}" @class(['opacity-60' => $return->isCancelled()])>
                    <x-ui.table-cell primary>
                        <span class="font-semibold text-ink">{{ $return->number() }}</span>
                        <span class="block text-xs text-ink-faint">
                            @if ($return->sale)<a href="{{ route('sales.show', $return->sale) }}" wire:navigate class="hover:text-link">{{ $return->sale->invoiceNumber() }}</a>@endif{{ $return->isCancelled() ? ' · cancelled' : '' }}
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Date">{{ $return->return_date->format('d M Y') }}</x-ui.table-cell>
                    <x-ui.table-cell label="Customer">{{ $return->customer?->name ?? 'Walk-in' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Value" class="font-semibold tabular-nums text-ink">Rs {{ number_format($return->value_total, 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Settled" class="text-sm">
                        {{ collect([
                            $return->refund_cash > 0 ? 'Cash Rs '.number_format($return->refund_cash, 2).($return->refund_method ? ' ('.$return->refund_method->label().')' : '') : null,
                            $return->refund_credit > 0 ? 'Credit Rs '.number_format($return->refund_credit, 2) : null,
                            $return->refund_exchange > 0 ? 'Exchange Rs '.number_format($return->refund_exchange, 2) : null,
                            $return->due_reduction > 0 ? 'Off dues Rs '.number_format($return->due_reduction, 2) : null,
                        ])->filter()->implode(' · ') ?: '—' }}
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Stock">{{ \App\ReportQueries\SalesReturnReport::itemsOutcome($return) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Reason" class="max-w-[14rem] text-sm">
                        {{ $return->reason ?: '—' }}
                        @if ($return->late_reason)
                            <span class="block text-xs text-warning">Late: {{ $return->late_reason }}</span>
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
    @endif
</div>
