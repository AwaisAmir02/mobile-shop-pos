<?php

use App\Enums\ShopTerm;
use App\Actions\CancelSale;
use App\Actions\RecordSalePayment;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Sale;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\ReportQueries\SalesReport;
use App\Services\InvoicePdfService;
use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Sales History')] class extends Component
{
    use GuardsExportSize, PicksPaymentMethod, Toasts, WithPagination;

    public string $from = '';
    public string $to = '';

    public ?int $payingId = null;
    public string $paymentAmount = '';

    public ?int $cancelingId = null;
    public string $cancelReason = '';

    /** Round B: a receipt from another branch, for goods brought back here. */
    public string $returnInvoice = '';

    /** Whether goods can be taken back here against another branch's sale: stock kept per branch, and more than one. */
    protected function returnsFromOtherBranches(): bool
    {
        $shopId = (int) Auth::user()->shop_id;

        return Auth::user()->hasAccessTo('sales-returns')
            && \App\Support\BranchStock::isOn($shopId)
            && \App\Support\BranchContext::current()->hasMultipleBranches($shopId);
    }

    /** Opens the return screen for a receipt from any branch: INV-000123 or just 123. */
    public function findForReturn(): void
    {
        abort_unless($this->returnsFromOtherBranches(), 403);

        $digits = preg_replace('/\D/', '', $this->returnInvoice);
        $sale = $digits !== '' ? Sale::findForReturn((int) $digits) : null;

        if ($sale === null || $sale->isCancelled()) {
            $this->addError('returnInvoice', 'No sale with that receipt number. Check the number on the receipt.');

            return;
        }

        $this->redirectRoute('sales.return', $sale, navigate: true);
    }

    public function updatingFrom(): void
    {
        $this->resetPage();
    }

    public function updatingTo(): void
    {
        $this->resetPage();
    }

    protected function report(): SalesReport
    {
        return new SalesReport($this->from, $this->to, includeCancelled: true);
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'sales' => $report->query()->latest()->paginate(15),
            'totalOutstanding' => $report->totalOutstanding(),
            'returnsFromOtherBranches' => $this->returnsFromOtherBranches(),
        ];
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdf(
            'Sales History',
            Auth::user()->shop,
            $report->filtersSummary(),
            $report->tableHeaders(),
            $report->tableRows(forExcel: false),
        ));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcel(
            'Sales History',
            Auth::user()->shop,
            $report->filtersSummary(),
            $report->tableHeaders(),
            $report->tableRows(forExcel: true),
            $report->columnTypes(),
        ));
    }

    public function clearDateFilters(): void
    {
        $this->reset(['from', 'to']);
    }

    public function downloadInvoice(int $saleId, InvoicePdfService $pdf): StreamedResponse
    {
        return $pdf->download(Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->findOrFail($saleId));
    }

    public function openRecordPayment(int $saleId): void
    {
        $sale = Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->findOrFail($saleId);
        abort_if($sale->isCancelled(), 403);

        $this->payingId = $saleId;
        $this->paymentAmount = '';
        $this->paymentMethod = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'record-payment-form');
    }

    public function submitPayment(): void
    {
        $sale = Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->findOrFail($this->payingId);
        abort_if($sale->isCancelled(), 403);

        $this->validate([
            'paymentAmount' => ['required', 'numeric', 'min:0.01', 'max:'.$sale->amountDue()],
        ]);

        [$paymentMethod, $shopAccountId] = $this->chosenPaymentMethod();

        try {
            RecordSalePayment::handle($sale, (float) $this->paymentAmount, Auth::id(), $paymentMethod, $shopAccountId);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Store credit's own errors (not enough of it) belong under the amount.
            throw $paymentMethod === \App\Enums\SalePaymentMethod::StoreCredit->value
                ? \Illuminate\Validation\ValidationException::withMessages(['paymentAmount' => collect($e->errors())->flatten()->first()])
                : $e;
        }

        $this->toastSuccess('Payment recorded.');
        $this->dispatch('close-modal', name: 'record-payment-form');
        $this->reset(['payingId', 'paymentAmount', 'paymentMethod']);
    }

    /** The store credit the customer of the sale being paid can use. */
    public function payingCredit(): float
    {
        $customerId = $this->payingId ? Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->whereKey($this->payingId)->value('customer_id') : null;

        return $customerId ? \App\Actions\StoreCredit::spendable((int) $customerId) : 0.0;
    }

    public function closePaymentForm(): void
    {
        $this->dispatch('close-modal', name: 'record-payment-form');
        $this->reset(['payingId', 'paymentAmount', 'paymentMethod']);
    }

    public function openCancel(int $saleId): void
    {
        abort_unless(Auth::user()->hasAccessTo('sales-edit-cancel'), 403);

        $this->cancelingId = $saleId;
        $this->cancelReason = '';
        $this->dispatch('open-modal', name: 'cancel-sale-form');
    }

    public function cancelSale(): void
    {
        abort_unless(Auth::user()->hasAccessTo('sales-edit-cancel'), 403);

        $sale = Sale::findOrFail($this->cancelingId);
        $result = CancelSale::handle($sale, Auth::id(), $this->cancelReason);

        $this->dispatch('close-modal', name: 'cancel-sale-form');
        $this->reset(['cancelingId', 'cancelReason']);

        $message = 'Sale cancelled and stock restored.';
        if (! empty($result['skipped'])) {
            $message .= ' Could not restock (product deleted): '.implode(', ', $result['skipped']).'.';
        }

        $this->toastSuccess($message);
    }

    public function closeCancelForm(): void
    {
        $this->dispatch('close-modal', name: 'cancel-sale-form');
        $this->reset(['cancelingId', 'cancelReason']);
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>
            Sales History
            <x-slot:actions>
                @if (auth()->user()->shop?->showsModule(\App\Enums\TypeModule::Sales))
                    <x-ui.button href="{{ route('sales.index') }}" wire:navigate variant="accent" size="sm">New Sale</x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="sales" label="Sales sections" />

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />

        @if ($from || $to)
            <x-ui.button type="button" variant="ghost" wire:click="clearDateFilters">
                Clear
            </x-ui.button>
        @endif

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Total Outstanding" :value="'Rs '.number_format($totalOutstanding, 2)" />
    </x-ui.stat-row>

    @if ($returnsFromOtherBranches)
        <form wire:submit="findForReturn" class="mb-6 flex flex-wrap items-end gap-3" data-return-any-branch>
            <x-ui.field label="Goods back from a sale at any branch" name="returnInvoice" for="returnInvoice" help="The receipt number. It goes into this branch's stock." class="w-full sm:w-72">
                <x-ui.input wire:model="returnInvoice" id="returnInvoice" placeholder="INV-000123" />
            </x-ui.field>
            <x-ui.button type="submit" variant="secondary">Return Items</x-ui.button>
        </form>
    @endif

    @if ($sales->isEmpty())
        <x-ui.empty-state
            title="No sales yet"
            description="Completed sales will show up here."
        >
            <x-slot name="action">
                @if (auth()->user()->shop?->showsModule(\App\Enums\TypeModule::Sales))
                    <x-ui.button href="{{ route('sales.index') }}" wire:navigate>New Sale</x-ui.button>
                @endif
            </x-slot>
        </x-ui.empty-state>
    @else
        <x-ui.table stack :headers="['Invoice', 'Date', ShopTerm::Customer->here(), 'Items', 'Total', 'Paid', 'Status', '']">
            @foreach ($sales as $sale)
                <x-ui.table-row wire:key="sale-{{ $sale->id }}" @class(['opacity-50' => $sale->isCancelled()])>
                    <x-ui.table-cell primary class="font-semibold text-ink">
                        <a href="{{ route('sales.show', $sale) }}" wire:navigate class="hover:text-link">
                            {{ $sale->invoiceNumber() }}
                        </a>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Date">{{ $sale->created_at->format('d M Y, h:i A') }}</x-ui.table-cell>
                    <x-ui.table-cell :label="ShopTerm::Customer->here()">{{ $sale->customer?->name ?? 'Walk-in' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Items">{{ $sale->items_count }}</x-ui.table-cell>
                    <x-ui.table-cell label="Total" class="font-semibold text-ink">Rs {{ number_format($sale->total, 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Paid">Rs {{ number_format($sale->amountPaid(), 2) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Status">
                        @if ($sale->isCancelled())
                            <x-ui.badge variant="danger">Cancelled</x-ui.badge>
                        @elseif ($sale->paymentStatus() === 'paid')
                            <x-ui.badge variant="success">Paid</x-ui.badge>
                        @elseif ($sale->paymentStatus() === 'partial')
                            <x-ui.badge variant="warning">Partial</x-ui.badge>
                        @else
                            <x-ui.badge variant="danger">Unpaid</x-ui.badge>
                        @endif
                        @if (! $sale->isCancelled() && $sale->hasReturns())
                            <x-ui.badge variant="info" data-has-returns>Returns</x-ui.badge>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell actions align="right">
                        <x-ui.row-actions label="Actions for {{ $sale->invoiceNumber() }}">
                            @if (! $sale->isCancelled() && $sale->amountDue() > 0)
                                <x-ui.menu-item wire:click="openRecordPayment({{ $sale->id }})">Record Payment</x-ui.menu-item>
                            @endif
                            <x-ui.menu-item wire:click="downloadInvoice({{ $sale->id }})">Download</x-ui.menu-item>
                            @if (! $sale->isCancelled() && auth()->user()->hasAccessTo('sales-returns'))
                                <x-ui.menu-item href="{{ route('sales.return', $sale) }}" wire:navigate>Return Items</x-ui.menu-item>
                            @endif
                            @if (! $sale->isCancelled() && ! $sale->hasReturns() && auth()->user()->hasAccessTo('sales-edit-cancel'))
                                <x-ui.menu-item href="{{ route('sales.edit', $sale) }}" wire:navigate>Edit</x-ui.menu-item>
                                <x-ui.menu-divider />
                                <x-ui.menu-item danger wire:click="openCancel({{ $sale->id }})">Delete</x-ui.menu-item>
                            @endif
                        </x-ui.row-actions>
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>

        <div class="mt-4">
            {{ $sales->links() }}
        </div>
    @endif

    <x-ui.modal name="record-payment-form" max-width="sm">
        <form wire:submit="submitPayment" class="p-6">
            <h2 class="text-lg font-semibold text-ink">Record Payment</h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Amount Paid Now" name="paymentAmount" for="paymentAmount">
                    <x-ui.input wire:model="paymentAmount" id="paymentAmount" type="number" min="0.01" step="0.01" autofocus />
                </x-ui.field>

                <x-sales.payment-method-picker :accounts="$this->paymentAccounts()" :value="$paymentMethod" amount="paymentAmount" :credit="$this->payingCredit()" />
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closePaymentForm">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="submitPayment">
                    Save Payment
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-sale-form" max-width="sm">
        <form wire:submit="cancelSale" class="p-6">
            <h2 class="text-lg font-semibold text-ink">Cancel This Sale?</h2>
            <p class="mt-2 text-sm text-ink-muted">
                This sale will be marked <strong>Cancelled</strong> and its stock will be restored. It will no longer count toward any total, report, or outstanding balance. This cannot be undone.
            </p>

            <div class="mt-5">
                <x-ui.field label="Reason" name="cancelReason" for="cancelReason" help="Optional">
                    <x-ui.input wire:model="cancelReason" id="cancelReason" />
                </x-ui.field>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeCancelForm">
                    Keep Sale
                </x-ui.button>

                <x-ui.button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancelSale">
                    Cancel Sale
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <livewire:shop-accounts.quick-create />
</div>
