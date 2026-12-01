<?php

use App\Enums\ReportPeriod;
use App\Enums\SalePaymentMethod;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\SalePayment;
use App\Models\User;
use App\ReportQueries\SalesReport;
use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Sales Report')] class extends Component
{
    use GuardsExportSize, Toasts;

    public string $from = '';
    public string $to = '';
    public string $customerId = '';
    public string $userId = '';
    public string $paymentMethod = '';
    public string $category = '';
    public string $productId = '';
    public string $period = 'day';

    public function mount(): void
    {
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    protected function report(): SalesReport
    {
        return new SalesReport($this->from, $this->to, false, $this->customerId, $this->userId, $this->paymentMethod, $this->category, $this->productId);
    }

    protected function periodCase(): ReportPeriod
    {
        return ReportPeriod::tryFrom($this->period) ?? ReportPeriod::Day;
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'cards' => $report->summaryCards(),
            'items' => $report->itemTotals(),
            'subtotals' => $report->subtotals($this->periodCase()),
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name']),
            'cashiers' => User::query()->where('shop_id', Auth::user()->shop_id)->orderBy('name')->get(['id', 'name']),
            // Only the ways this shop has actually been paid.
            'methods' => SalePayment::query()->whereNotNull('payment_method')->distinct()->pluck('payment_method')
                ->map(fn ($value) => $value instanceof SalePaymentMethod ? $value : SalePaymentMethod::tryFrom((string) $value))->filter()->unique()->sortBy(fn (SalePaymentMethod $m) => $m->label())->values(),
            'categories' => MainCategory::query()->orderBy('name')->get(['slug', 'name']),
            'products' => Product::query()->orderBy('name')->get(['id', 'name']),
        ];
    }

    /** The day or month table first, then every invoice behind it. */
    protected function sections(SalesReport $report, bool $forExcel): array
    {
        $period = $this->periodCase();

        return [
            ['title' => 'By '.$period->label(), 'headers' => $report->subtotalHeaders(), 'rows' => $report->subtotalRows($period, $forExcel), 'columnTypes' => $report->subtotalColumnTypes()],
            ['title' => 'Invoices', 'headers' => $report->invoiceHeaders(), 'rows' => $report->invoiceRows($forExcel), 'columnTypes' => $report->invoiceColumnTypes()],
        ];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdfSections('Sales Report', Auth::user()->shop->name, $report->filtersSummary(), $this->sections($report, false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcelSections('Sales Report', Auth::user()->shop->name, $report->filtersSummary(), $this->sections($report, true)));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports">Sales Report</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to) + (int) filled($customerId) + (int) filled($userId) + (int) filled($paymentMethod) + (int) filled($category) + (int) filled($productId)">
        <x-ui.date-range />

        <x-ui.field label="Customer" name="customerId" for="customerId" class="w-full sm:w-48">
            <x-ui.select wire:model.live="customerId" id="customerId">
                <option value="">All customers</option>
                @foreach ($customers as $customer)
                    <option value="{{ $customer->id }}">{{ $customer->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Cashier" name="userId" for="userId" class="w-full sm:w-40">
            <x-ui.select wire:model.live="userId" id="userId">
                <option value="">Everyone</option>
                @foreach ($cashiers as $cashier)
                    <option value="{{ $cashier->id }}">{{ $cashier->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Paid by" name="paymentMethod" for="paymentMethod" class="w-full sm:w-40">
            <x-ui.select wire:model.live="paymentMethod" id="paymentMethod">
                <option value="">Any way</option>
                @foreach ($methods as $method)
                    <option value="{{ $method->value }}">{{ $method->label() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-ui.field label="Category" name="category" for="category" class="w-full sm:w-40">
            <x-ui.select wire:model.live="category" id="category">
                <option value="">All categories</option>
                @foreach ($categories as $option)
                    <option value="{{ $option->slug }}">{{ $option->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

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
        @foreach ($cards as $card)
            <x-ui.stat :label="$card['label']" :value="$card['value']" :sub="$card['sub'] ?? null" />
        @endforeach
        @if ($items !== null)
            <x-ui.stat label="Matching Items" :value="'Rs '.number_format($items['sales'], 2)" :sub="'Quantity '.\App\Support\Quantity::plain($items['quantity']).' on these invoices'" />
        @endif
    </x-ui.stat-row>

    <div class="mb-3 flex items-center justify-between gap-3">
        <h2 class="text-sm font-semibold text-ink">By {{ strtolower(\App\Enums\ReportPeriod::tryFrom($period)?->label() ?? 'day') }}</h2>
        <x-ui.segmented name="period" label="Group by" wire:model.live="period" :options="collect(\App\Enums\ReportPeriod::cases())->mapWithKeys(fn ($p) => [$p->value => $p->label()])->all()" class="w-48" />
    </div>

    @if ($subtotals === [])
        <x-ui.empty-state title="No sales in this period" description="Pick another date range or clear a filter." />
    @else
        <x-ui.table stack :headers="['Period', 'Invoices', 'Revenue', 'Discount', 'Returns', 'Net Sales', 'Outstanding']" data-sales-subtotals>
            @foreach ($subtotals as $row)
                <x-ui.table-row wire:key="period-{{ $row['period'] }}" data-period="{{ $row['period'] }}">
                    <x-ui.table-cell primary class="font-medium text-ink">{{ $row['label'] }}</x-ui.table-cell>
                    <x-ui.table-cell label="Invoices" class="tabular-nums">{{ $row['invoices'] }}</x-ui.table-cell>
                    <x-ui.table-cell label="Revenue" class="tabular-nums">Rs {{ number_format($row['revenue'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Discount" class="tabular-nums">Rs {{ number_format($row['discount'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Returns" class="tabular-nums">Rs {{ number_format($row['returns'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Net Sales" class="font-semibold tabular-nums text-ink">Rs {{ number_format($row['net'], 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Outstanding" class="tabular-nums">Rs {{ number_format($row['outstanding'], 2) }}</x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <p class="mt-3 text-xs text-ink-faint">Returns are counted on the day the goods came back. Outstanding is what each period's sales still owe today. Every invoice behind these figures is in the export.</p>
    @endif
</div>
