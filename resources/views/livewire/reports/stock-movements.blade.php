<?php

use App\Enums\StockMovementKind;
use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\ReportQueries\StockMovementHealth;
use App\ReportQueries\StockMovementReport;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Every change to stock, with what moved it (StockMovementReport), and whether the log adds up (StockMovementHealth). */
new #[Layout('layouts.app')] #[Title('Stock Movements')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts, WithPagination;

    #[Url(as: 'product', except: '')]
    public string $productId = '';

    public string $from = '';
    public string $to = '';
    public string $kind = '';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['productId', 'from', 'to', 'kind'], true)) {
            $this->resetPage();
        }
    }

    protected function report(): StockMovementReport
    {
        return new StockMovementReport(Auth::user()->shop, $this->productId, $this->from, $this->to, StockMovementKind::tryFrom($this->kind));
    }

    protected function reportTitle(): string
    {
        return 'Stock Movements';
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'rows' => $report->query()->with(['product', 'user', 'source', 'stockIn'])->orderByDesc('moved_on')->orderByDesc('id')->paginate(25),
            'summary' => $report->productSummary(),
            'trackedFrom' => $report->trackedFrom(),
            'beforeTracking' => $report->startsBeforeTracking(),
            'mismatches' => ($health = new StockMovementHealth(Auth::user()->shop_id))->mismatches(),
            'uncovered' => $health->uncovered(),
            'branchMismatches' => $health->branchMismatches(),
            'products' => Product::query()->orderBy('name')->get(['id', 'name', 'unit']),
            'product' => $this->productId !== '' ? Product::find($this->productId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Every change to stock, with what moved it">Stock Movements</x-ui.page-header>
    </x-slot>

    @if ($mismatches->isNotEmpty())
        <div class="mb-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm text-warning" data-stock-health>
            <p class="font-semibold">{{ $mismatches->count() }} {{ $mismatches->count() === 1 ? 'product\'s' : 'products\'' }} stock doesn't match its movements: {{ $mismatches->take(5)->pluck('name')->implode(', ') }}{{ $mismatches->count() > 5 ? '…' : '' }}</p>
            <p class="mt-1">Something changed stock without logging it. Please tell support.</p>
        </div>
    @endif

    @if ($uncovered->isNotEmpty() || $branchMismatches->isNotEmpty())
        <div class="mb-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm text-warning" data-stock-batch-health>
            @if ($uncovered->isNotEmpty())
                <p class="font-semibold">{{ $uncovered->count() }} {{ str('product')->plural($uncovered->count()) }} with stock its batches don't hold exactly: {{ $uncovered->take(5)->pluck('name')->implode(', ') }}{{ $uncovered->count() > 5 ? '…' : '' }}</p>
            @endif
            @if ($branchMismatches->isNotEmpty())
                <p class="font-semibold">{{ $branchMismatches->count() }} branch {{ str('stock figure')->plural($branchMismatches->count()) }} out of step with the log: {{ $branchMismatches->take(5)->map(fn ($row) => $row->name.' at '.$row->branch)->implode(', ') }}{{ $branchMismatches->count() > 5 ? '…' : '' }}</p>
            @endif
            <p class="mt-1">Please tell support.</p>
        </div>
    @endif

    <x-ui.filter-bar :active="(int) filled($productId) + (int) filled($from) + (int) filled($to) + (int) filled($kind)">
        <x-ui.field label="Product" name="productId" for="productId" class="w-full sm:w-56">
            <x-ui.select wire:model.live="productId" id="productId">
                <option value="">All products</option>
                @foreach ($products as $option)
                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.date-range />

        <x-ui.field label="Kind" name="kind" for="kind" class="w-full sm:w-48">
            <x-ui.select wire:model.live="kind" id="kind">
                <option value="">Every kind</option>
                @foreach (\App\Enums\StockMovementKind::cases() as $option)
                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    @if ($summary !== null && $product !== null)
        <x-ui.stat-row>
            <x-ui.stat label="At the start" :value="$summary['opening'] !== null ? $product->unit->amount($summary['opening']) : 'Not available'" :sub="$summary['opening'] === null ? 'Tracking started on '.\Carbon\Carbon::parse($trackedFrom)->format('d M Y') : null" />
            <x-ui.stat label="In" :value="'+'.$product->unit->amount($summary['in'])" />
            <x-ui.stat label="Out" :value="$product->unit->amount($summary['out'])" />
            <x-ui.stat label="At the end" :value="$summary['closing'] !== null ? $product->unit->amount($summary['closing']) : 'Not available'" tone="brand" />
        </x-ui.stat-row>
    @endif

    @if ($beforeTracking)
        <x-ui.note data-before-tracking>Not available: tracking started on {{ \Carbon\Carbon::parse($trackedFrom)->format('d M Y') }}. Stock before then wasn't recorded move by move, so it can't be shown for earlier dates.</x-ui.note>
    @endif

    @if ($rows->isEmpty())
        <x-ui.empty-state title="No stock movements in this period" description="Pick another date range, product or kind." />
    @else
        <x-ui.table stack :headers="['Date', 'Product', 'Kind', 'Quantity', 'Balance After', 'Reference', 'Cost', 'Entered By']" data-stock-movements>
            @foreach ($rows as $row)
                <x-ui.table-row wire:key="movement-{{ $row->id }}" data-movement="{{ $row->id }}">
                    <x-ui.table-cell primary>
                        <span class="font-medium text-ink">{{ $row->moved_on->format('d M Y') }}</span>
                        @if ($row->created_at && $row->created_at->toDateString() !== $row->moved_on->toDateString())
                            <span class="block text-xs text-ink-faint">Entered {{ $row->created_at->format('d M Y') }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Product">
                        {{ $row->product?->name ?? 'Deleted product' }}
                        @if ($row->stockIn)
                            <span class="block text-xs text-ink-faint">Batch received {{ $row->stockIn->stock_date->format('d M Y') }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Kind">
                        {{ $row->kind->label() }}
                        @if ($row->note)
                            <span class="block max-w-[16rem] truncate text-xs text-ink-faint">{{ $row->note }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Quantity" :class="'font-semibold tabular-nums '.(\App\Support\Quantity::compare($row->quantity, 0) > 0 ? 'text-success' : 'text-danger')">{{ \App\Support\Quantity::compare($row->quantity, 0) > 0 ? '+' : '' }}{{ \App\Support\Quantity::plain($row->quantity) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Balance After" class="tabular-nums">{{ \App\Support\Quantity::plain($row->balance_after) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Reference">{{ \App\ReportQueries\StockMovementReport::reference($row) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Cost" class="tabular-nums">{{ $row->cost_price !== null ? 'Rs '.number_format($row->cost_price, 2) : '—' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Entered By">{{ $row->user?->name ?? '—' }}</x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>

        <div class="mt-4">{{ $rows->links() }}</div>
        <p class="mt-3 text-xs text-ink-faint">Dates are the document's own date, so a backdated sale shows on its day. Balance After is the stock right after the row was entered.</p>
    @endif
</div>
