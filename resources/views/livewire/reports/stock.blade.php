<?php

use App\Enums\StockLevel;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\MainCategory;
use App\ReportQueries\StockReport;
use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Stock in Hand')] class extends Component
{
    use GuardsExportSize, Toasts;

    public string $search = '';
    public string $category = '';
    public string $level = '';

    protected function report(): StockReport
    {
        return new StockReport($this->search, $this->category, StockLevel::tryFrom($this->level));
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'rows' => $report->rows(),
            'byCategory' => $report->categoryTotals(),
            'totals' => $report->totals(),
            'categories' => MainCategory::query()->orderBy('name')->get(['slug', 'name']),
        ];
    }

    /** The category subtotals first, then every product. */
    protected function sections(StockReport $report, bool $forExcel): array
    {
        return [
            ['title' => 'By category', 'headers' => $report->categoryHeaders(), 'rows' => $report->categoryRows($forExcel), 'columnTypes' => $report->categoryColumnTypes()],
            ['title' => 'Products', 'headers' => $report->tableHeaders(), 'rows' => $report->tableRows($forExcel), 'columnTypes' => $report->columnTypes()],
        ];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdfSections('Stock in Hand', Auth::user()->shop->name, $report->filtersSummary(), $this->sections($report, false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcelSections('Stock in Hand', Auth::user()->shop->name, $report->filtersSummary(), $this->sections($report, true)));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Today's stock, valued batch by batch">Stock in Hand</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($search) + (int) filled($category) + (int) filled($level)">
        <x-ui.field label="Search" name="search" for="search" class="w-full sm:w-56">
            <x-ui.input wire:model.live.debounce.400ms="search" id="search" type="search" placeholder="Product name" />
        </x-ui.field>

        <x-ui.field label="Category" name="category" for="category" class="w-full sm:w-44">
            <x-ui.select wire:model.live="category" id="category">
                <option value="">All categories</option>
                @foreach ($categories as $option)
                    <option value="{{ $option->slug }}">{{ $option->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Stock" name="level" for="level" class="w-full sm:w-40">
            <x-ui.select wire:model.live="level" id="level">
                <option value="">All products</option>
                @foreach (\App\Enums\StockLevel::filters() as $option)
                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Value at Cost" :value="'Rs '.number_format($totals['cost'], 2)" :sub="$totals['products'].' products'" tone="brand" />
        <x-ui.stat label="Value at Selling Price" :value="'Rs '.number_format($totals['selling'], 2)" />
        <x-ui.stat label="Low Stock" :value="number_format($totals['low'])" :sub="'Out of stock: '.number_format($totals['out'])" />
    </x-ui.stat-row>

    @if ($rows === [])
        <x-ui.empty-state title="No products match" description="Clear a filter to see more products." />
    @else
        <x-ui.table stack :headers="['Category', 'Products', 'Value at Cost', 'Value at Selling Price']" data-stock-categories>
            @foreach ($byCategory as $row)
                <x-ui.table-row wire:key="category-{{ $loop->index }}">
                    <x-ui.table-cell primary class="font-medium text-ink">{{ $row['category'] }}</x-ui.table-cell>
                    <x-ui.table-cell label="Products" class="tabular-nums">{{ $row['products'] }}</x-ui.table-cell>
                    <x-ui.table-cell label="Value at Cost" class="font-semibold tabular-nums text-ink">Rs {{ number_format($row['cost'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Value at Selling Price" class="tabular-nums">Rs {{ number_format($row['selling'], 2) }}</x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>

        <div class="mt-6">
            <x-ui.table stack :headers="['Product', 'Category', 'In Stock', 'Value at Cost', 'Value at Selling Price']" data-stock-products>
                @foreach ($rows as $row)
                    <x-ui.table-row wire:key="product-{{ $row['id'] }}" data-product="{{ $row['id'] }}">
                        <x-ui.table-cell primary class="font-medium text-ink">
                            {{ $row['name'] }}
                            @if ($row['level'] !== \App\Enums\StockLevel::InStock)
                                <x-ui.badge :variant="$row['level'] === \App\Enums\StockLevel::Out ? 'danger' : 'warning'">{{ $row['level']->label() }}</x-ui.badge>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Category">{{ $row['category'] }}</x-ui.table-cell>
                        <x-ui.table-cell label="In Stock" class="tabular-nums">{{ $row['quantity'] }}</x-ui.table-cell>
                        <x-ui.table-cell label="Value at Cost" class="tabular-nums">Rs {{ number_format($row['cost'], 2) }}</x-ui.table-cell>
                        <x-ui.table-cell label="Value at Selling Price" class="tabular-nums">Rs {{ number_format($row['selling'], 2) }}</x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
        </div>
        <p class="mt-3 text-xs text-ink-faint">Stock is the whole shop's, not one branch's. Each batch is valued at its own cost and price; stock not in a batch is valued at the product's.</p>
    @endif
</div>
