<?php

use App\Enums\PurchaseGrouping;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\Vendor;
use App\ReportQueries\PurchaseReport;
use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Purchase Report')] class extends Component
{
    use GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';
    public string $vendorId = '';
    public string $productId = '';
    public string $groupBy = 'vendor';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): PurchaseReport
    {
        // Vendor names follow the Vendors permission, as on Stock In receipts.
        return new PurchaseReport($this->from, $this->to, Auth::user()->hasAccessTo('vendors') ? $this->vendorId : '', $this->productId);
    }

    protected function grouping(): PurchaseGrouping
    {
        return PurchaseGrouping::tryFrom($this->groupBy) ?? PurchaseGrouping::Vendor;
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'totals' => $report->totals(),
            'rows' => $report->grouped($this->grouping()),
            'grouping' => $this->grouping(),
            'vendors' => Auth::user()->hasAccessTo('vendors') ? Vendor::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'products' => Product::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();
        $by = $this->grouping();

        return $this->guardExportSize(fn () => $exportService->toPdf('Purchase Report', Auth::user()->shop->name, $report->filtersSummary($by), $report->groupHeaders($by), $report->groupRows($by, forExcel: false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();
        $by = $this->grouping();

        return $this->guardExportSize(fn () => $exportService->toExcel('Purchase Report', Auth::user()->shop->name, $report->filtersSummary($by), $report->groupHeaders($by), $report->groupRows($by, forExcel: true), $report->groupColumnTypes($by)));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports">Purchase Report</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to) + (int) filled($vendorId) + (int) filled($productId)">
        <x-ui.date-range />

        @if (auth()->user()->hasAccessTo('vendors'))
            <x-ui.field label="Vendor" name="vendorId" for="vendorId" class="w-full sm:w-48">
                <x-ui.select wire:model.live="vendorId" id="vendorId">
                    <option value="">All vendors</option>
                    @foreach ($vendors as $vendor)
                        <option value="{{ $vendor->id }}">{{ $vendor->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        @endif

        <x-ui.field label="Product" name="productId" for="productId" class="w-full sm:w-48">
            <x-ui.select wire:model.live="productId" id="productId">
                <option value="">All products</option>
                @foreach ($products as $product)
                    <option value="{{ $product->id }}">{{ $product->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Purchases" :value="'Rs '.number_format($totals['purchases'], 2)" :sub="$totals['receipts'].' receipts, '.$totals['lines'].' lines'" tone="brand" />
        <x-ui.stat label="Paid" :value="'Rs '.number_format($totals['paid'], 2)" sub="On this period's purchases" />
        <x-ui.stat label="Owed" :value="'Rs '.number_format($totals['owed'], 2)" sub="Still owed on them today" />
        @if ($totals['returns'] > 0)
            <x-ui.stat label="Returned to Vendors" :value="'Rs '.number_format($totals['returns'], 2)" :sub="'Net purchases Rs '.number_format($totals['net'], 2)" />
        @endif
    </x-ui.stat-row>

    @if ($totals['noCostLines'] > 0)
        <x-ui.note>{{ $totals['noCostLines'] }} {{ $totals['noCostLines'] === 1 ? 'line has' : 'lines have' }} no cost price, so {{ $totals['noCostLines'] === 1 ? 'it adds' : 'they add' }} nothing to the money figures.</x-ui.note>
    @endif

    <div class="mb-3 flex items-center justify-end">
        <x-ui.segmented name="groupBy" label="Group by" wire:model.live="groupBy" :options="collect(\App\Enums\PurchaseGrouping::cases())->mapWithKeys(fn ($g) => [$g->value => $g->label()])->all()" class="w-full sm:w-72" />
    </div>

    @if ($rows === [])
        <x-ui.empty-state title="No purchases in this period" description="Pick another date range or clear a filter." />
    @else
        <x-ui.table stack :headers="$grouping === \App\Enums\PurchaseGrouping::Receipt ? ['Receipt', 'Date', 'Vendor', 'Lines', 'Purchases', 'Paid', 'Owed'] : [$grouping->label(), 'Lines', ...($grouping === \App\Enums\PurchaseGrouping::Product ? ['Quantity'] : []), 'Purchases', 'Paid', 'Owed']" data-purchase-groups="{{ $grouping->value }}">
            @foreach ($rows as $row)
                <x-ui.table-row wire:key="group-{{ $row['key'] }}" data-group="{{ $row['key'] }}">
                    <x-ui.table-cell primary class="font-medium text-ink">{{ $row['label'] }}</x-ui.table-cell>
                    @if ($grouping === \App\Enums\PurchaseGrouping::Receipt)
                        <x-ui.table-cell label="Date">{{ \Carbon\Carbon::parse($row['date'])->format('d M Y') }}</x-ui.table-cell>
                        <x-ui.table-cell label="Vendor">{{ $row['sub'] }}</x-ui.table-cell>
                    @endif
                    <x-ui.table-cell label="Lines" class="tabular-nums">{{ $row['lines'] }}</x-ui.table-cell>
                    @if ($grouping === \App\Enums\PurchaseGrouping::Product)
                        <x-ui.table-cell label="Quantity" class="tabular-nums">{{ $row['quantity'] }}</x-ui.table-cell>
                    @endif
                    <x-ui.table-cell label="Purchases" class="font-semibold tabular-nums text-ink">Rs {{ number_format($row['purchases'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Paid" class="tabular-nums">Rs {{ number_format($row['paid'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Owed" class="tabular-nums">Rs {{ number_format($row['owed'], 2) }}</x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <p class="mt-3 text-xs text-ink-faint">Owed is before any debit notes or vendor credit, as on Stock In receipts. Lines saved before receipts were numbered each count as a receipt of their own.</p>
    @endif
</div>
