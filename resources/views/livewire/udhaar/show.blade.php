<?php

use App\Enums\ShopTerm;
use App\Actions\CancelUdhaarTransaction;
use App\Actions\CreateUdhaarTransaction;
use App\Actions\RecordModulePayment;
use App\Actions\RecordSalePayment;
use App\Actions\UpdateUdhaarTransaction;
use App\Exports\TableExport;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\BalanceLoad;
use App\Models\BillPayment;
use App\Models\Customer;
use App\Models\NadraVerification;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Models\ServicePayment;
use App\Models\SimSale;
use App\Models\UdhaarTransaction;
use App\Models\WalletLoad;
use App\Services\TableExportService;
use App\Support\InstallmentSchedule;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Udhaar History')] class extends Component
{
    use \App\Livewire\Concerns\ChoosesPaymentSource;

    use GuardsExportSize, PicksPaymentMethod, Toasts;

    public Customer $customer;

    public string $type = 'given';
    public string $amount = '';
    public string $transaction_date = '';
    public string $note = '';

    public string $settlingSource = '';
    public ?int $settlingId = null;
    public string $dueSettleAmount = '';

    public ?int $editingId = null;
    public string $editType = '';
    public string $editAmount = '';
    public string $editTransactionDate = '';
    public string $editNote = '';

    public ?int $cancelingId = null;
    public string $cancelReason = '';

    /**
     * Customers and vendors belong to the whole shop, so this screen shows
     * every branch's lines and balances to everyone, restricted staff
     * included. boot() runs on every Livewire request, not just the first.
     */
    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(Customer $customer): void
    {
        $this->customer = $customer;
        $this->transaction_date = now()->toDateString();
    }

    public function rendering($view): void
    {
        $view->title($this->customer->name.' — '.ShopTerm::say('Udhaar History'));
    }

    public function with(): array
    {
        $this->customer->load([
            'udhaarTransactions' => fn ($query) => $query->withoutGlobalScope(ExcludesCancelledScope::class),
            'udhaarTransactions.user',
            'udhaarTransactions.reverses',
        ]);

        $running = 0.0;
        $rows = $this->customer->udhaarTransactions->map(function (UdhaarTransaction $transaction) use (&$running) {
            if (! $transaction->isCancelled()) {
                $running += $transaction->signedAmount();
            }

            return [
                'transaction' => $transaction,
                'runningBalance' => $running,
            ];
        })->reverse()->values();

        $dues = $this->duesForCustomer();

        // The headline balance is the real Udhaar loan PLUS everything in
        // "Other Amounts Owed" below — the customer's one true combined
        // number, per the standing rule that this customer's headline
        // balance means everything they currently owe, not just the loan.
        // The ledger table's own per-transaction running balance above
        // ($running, captured per row before this addition) is untouched —
        // that column describes the loan's own history, not this headline.
        $balance = $running + $dues->sum('amountDue');

        return [
            'rows' => $rows,
            'balance' => $balance,
            'status' => match (true) {
                $balance > 0 => 'due',
                $balance < 0 => 'advance',
                default => 'settled',
            },
            'dues' => $dues,
        ];
    }

    /**
     * Everything else this customer still owes across other modules. Each
     * row stays individually labeled and individually payable — settling a
     * row here only ever updates that row's own source record, never the
     * Udhaar ledger itself — but its total now feeds into the headline
     * balance/status above (see with()), rather than being a plain
     * separate checklist.
     *
     * Wallet Loads count in both directions: the shop always hands over the
     * full amount, so any unpaid part is the customer's due. Only older Cash
     * Out entries flagged excluded_from_dues (recorded under the old reading)
     * stay out — see WalletLoad::scopeCountsAsDue().
     */
    protected function duesForCustomer(): Collection
    {
        $customerId = $this->customer->id;
        $rows = collect();

        Sale::where('customer_id', $customerId)->owedByCustomer()->orderBy('sales.id')->with('installments')->get()
            ->each(function (Sale $sale) use ($rows) {
                if ($sale->amountDue() > 0) {
                    $schedule = InstallmentSchedule::for($sale);
                    $rows->push([
                        'source' => 'sale',
                        'sourceLabel' => $schedule ? 'Instalments' : 'Sale',
                        'id' => $sale->id,
                        'description' => $sale->invoiceNumber(),
                        'note' => $schedule?->summary(),
                        'overdue' => $schedule ? $schedule->overdueAmount() > 0 : false,
                        'date' => $sale->created_at,
                        'amountDue' => $sale->amountDue(),
                    ]);
                }
            });

        WalletLoad::where('customer_id', $customerId)->countsAsDue()->get()
            ->each(function (WalletLoad $load) use ($rows) {
                if ($load->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'wallet_load',
                        'sourceLabel' => 'Wallet Load',
                        'id' => $load->id,
                        'description' => $load->receiptNumber().' · '.$load->provider,
                        'date' => $load->created_at,
                        'amountDue' => $load->amountOwed(),
                    ]);
                }
            });

        BalanceLoad::where('customer_id', $customerId)->get()
            ->each(function (BalanceLoad $load) use ($rows) {
                if ($load->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'balance_load',
                        'sourceLabel' => 'Balance Load',
                        'id' => $load->id,
                        'description' => $load->receiptNumber().' · '.$load->network,
                        'date' => $load->created_at,
                        'amountDue' => $load->amountOwed(),
                    ]);
                }
            });

        BillPayment::where('customer_id', $customerId)->with('billCategory')->get()
            ->each(function (BillPayment $payment) use ($rows) {
                if ($payment->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'bill_payment',
                        'sourceLabel' => 'Bill',
                        'id' => $payment->id,
                        'description' => $payment->receiptNumber().' · '.($payment->billCategory?->name ?? $payment->consumer_name),
                        'date' => $payment->created_at,
                        'amountDue' => $payment->amountOwed(),
                    ]);
                }
            });

        Repair::where('customer_id', $customerId)->get()
            ->each(function (Repair $repair) use ($rows) {
                if ($repair->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'repair',
                        'sourceLabel' => 'Repair',
                        'id' => $repair->id,
                        'description' => $repair->receiptNumber().' · '.$repair->categoryLabel(),
                        'date' => $repair->created_at,
                        'amountDue' => $repair->amountOwed(),
                    ]);
                }
            });

        NadraVerification::where('customer_id', $customerId)->get()
            ->each(function (NadraVerification $verification) use ($rows) {
                if ($verification->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'nadra_verification',
                        'sourceLabel' => 'NADRA Verification',
                        'id' => $verification->id,
                        'description' => $verification->receiptNumber(),
                        'date' => $verification->created_at,
                        'amountDue' => $verification->amountOwed(),
                    ]);
                }
            });

        SimSale::where('customer_id', $customerId)->get()
            ->each(function (SimSale $simSale) use ($rows) {
                if ($simSale->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'sim_sale',
                        'sourceLabel' => 'SIM Sale',
                        'id' => $simSale->id,
                        'description' => $simSale->receiptNumber().' · '.$simSale->network,
                        'date' => $simSale->created_at,
                        'amountDue' => $simSale->amountOwed(),
                    ]);
                }
            });

        ServicePayment::where('customer_id', $customerId)->with('serviceCategory')->get()
            ->each(function (ServicePayment $payment) use ($rows) {
                if ($payment->amountOwed() > 0) {
                    $rows->push([
                        'source' => 'service_payment',
                        'sourceLabel' => 'Service',
                        'id' => $payment->id,
                        'description' => $payment->receiptNumber().' · '.($payment->serviceCategory?->name ?? '—'),
                        'date' => $payment->created_at,
                        'amountDue' => $payment->amountOwed(),
                    ]);
                }
            });

        return $rows->sortByDesc('date')->values();
    }

    protected function dueRecordFor(string $source, int $id): Model
    {
        $model = match ($source) {
            'sale' => Sale::findOrFail($id),
            'wallet_load' => WalletLoad::findOrFail($id),
            'balance_load' => BalanceLoad::findOrFail($id),
            'bill_payment' => BillPayment::findOrFail($id),
            'repair' => Repair::findOrFail($id),
            'nadra_verification' => NadraVerification::findOrFail($id),
            'sim_sale' => SimSale::findOrFail($id),
            'service_payment' => ServicePayment::findOrFail($id),
            default => abort(404),
        };

        // A tampered source/id pair must never settle another customer's
        // balance — every source here carries a customer_id to check.
        abort_unless((int) $model->customer_id === $this->customer->id, 403);

        return $model;
    }

    public function openSettleDue(string $source, int $id): void
    {
        $this->settlingSource = $source;
        $this->settlingId = $id;
        $this->dueSettleAmount = '';
        $this->paymentMethod = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'settle-due-form');
    }

    public function submitDueSettlement(): void
    {
        $record = $this->dueRecordFor($this->settlingSource, $this->settlingId);
        $amountDue = $this->settlingSource === 'sale' ? $record->amountDue() : $record->amountOwed();

        $this->validate([
            'dueSettleAmount' => ['required', 'numeric', 'min:0.01', 'max:'.$amountDue],
        ]);

        [$paymentMethod, $shopAccountId] = $this->chosenPaymentMethod();

        if ($this->settlingSource === 'sale') {
            RecordSalePayment::handle($record, (float) $this->dueSettleAmount, Auth::id(), $paymentMethod, $shopAccountId);
        } else {
            // Counter services now keep how they were paid too (a Wallet Load knows its own way).
            RecordModulePayment::handle($record, (float) $this->dueSettleAmount, $paymentMethod, $shopAccountId, Auth::id());
        }

        $this->toastSuccess('Payment recorded.');
        $this->dispatch('close-modal', name: 'settle-due-form');
        $this->reset(['settlingSource', 'settlingId', 'dueSettleAmount', 'paymentMethod']);
    }

    public function closeDueSettlement(): void
    {
        $this->dispatch('close-modal', name: 'settle-due-form');
        $this->reset(['settlingSource', 'settlingId', 'dueSettleAmount', 'paymentMethod']);
    }

    public function openAddTransaction(): void
    {
        $this->reset(['amount', 'note']);
        $this->type = 'given';
        $this->transaction_date = now()->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'transaction-form');
    }

    public function save(): void
    {
        $this->validate(CreateUdhaarTransaction::rules());

        CreateUdhaarTransaction::handle($this->customer, $this->type, $this->amount, $this->transaction_date, $this->note, ...$this->paidFromParts());
        $this->paidFrom = 'cash';

        $this->toastSuccess('Transaction recorded.');
        $this->dispatch('close-modal', name: 'transaction-form');
        $this->reset(['amount', 'note']);
    }

    public function closeForm(): void
    {
        $this->dispatch('close-modal', name: 'transaction-form');
    }

    public function reverse(int $transactionId): void
    {
        $original = UdhaarTransaction::withoutGlobalScope(ExcludesCancelledScope::class)->where('customer_id', $this->customer->id)->findOrFail($transactionId);

        if ($original->type->isReversal()) {
            $this->toastError('A reversal entry cannot itself be reversed.');

            return;
        }

        if ($original->isReversed()) {
            $this->toastError('This transaction has already been reversed.');

            return;
        }

        if ($original->isCancelled()) {
            $this->toastError('A cancelled transaction cannot be reversed.');

            return;
        }

        UdhaarTransaction::create([
            'customer_id' => $this->customer->id,
            'user_id' => Auth::id(),
            'type' => $original->type->reversalTypeFor(),
            'amount' => $original->amount,
            'transaction_date' => now()->toDateString(),
            'note' => 'Correction of transaction #'.$original->id,
            'reverses_transaction_id' => $original->id,
        ]);

        $this->toastSuccess('Transaction reversed.');
    }

    public function openEdit(int $transactionId): void
    {
        $transaction = UdhaarTransaction::withoutGlobalScope(ExcludesCancelledScope::class)->where('customer_id', $this->customer->id)->findOrFail($transactionId);

        abort_unless($transaction->isActionable(), 403);

        $this->editingId = $transaction->id;
        $this->editType = $transaction->type->value;
        $this->editAmount = (string) $transaction->amount;
        $this->editTransactionDate = $transaction->transaction_date->toDateString();
        $this->editNote = $transaction->note ?? '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'edit-transaction-form');
    }

    public function saveEdit(): void
    {
        $transaction = UdhaarTransaction::withoutGlobalScope(ExcludesCancelledScope::class)->where('customer_id', $this->customer->id)->findOrFail($this->editingId);

        abort_unless($transaction->isActionable(), 403);

        $rules = UpdateUdhaarTransaction::rules();

        $this->validate([
            'editType' => $rules['type'],
            'editAmount' => $rules['amount'],
            'editTransactionDate' => $rules['transaction_date'],
            'editNote' => $rules['note'],
        ]);

        UpdateUdhaarTransaction::handle($transaction, [
            'type' => $this->editType,
            'amount' => (float) $this->editAmount,
            'transaction_date' => $this->editTransactionDate,
            'note' => $this->editNote,
        ], Auth::id());

        $this->toastSuccess('Transaction updated.');
        $this->dispatch('close-modal', name: 'edit-transaction-form');
        $this->reset(['editingId', 'editType', 'editAmount', 'editTransactionDate', 'editNote']);
    }

    public function closeEditForm(): void
    {
        $this->dispatch('close-modal', name: 'edit-transaction-form');
        $this->reset(['editingId', 'editType', 'editAmount', 'editTransactionDate', 'editNote']);
    }

    public function openCancel(int $transactionId): void
    {
        $transaction = UdhaarTransaction::withoutGlobalScope(ExcludesCancelledScope::class)->where('customer_id', $this->customer->id)->findOrFail($transactionId);

        abort_unless($transaction->isActionable(), 403);

        $this->cancelingId = $transaction->id;
        $this->cancelReason = '';
        $this->dispatch('open-modal', name: 'cancel-transaction-form');
    }

    public function cancelTransaction(): void
    {
        $transaction = UdhaarTransaction::withoutGlobalScope(ExcludesCancelledScope::class)->where('customer_id', $this->customer->id)->findOrFail($this->cancelingId);

        abort_unless($transaction->isActionable(), 403);

        CancelUdhaarTransaction::handle($transaction, Auth::id(), $this->cancelReason);

        $this->dispatch('close-modal', name: 'cancel-transaction-form');
        $this->reset(['cancelingId', 'cancelReason']);

        $this->toastSuccess('Transaction cancelled.');
    }

    public function closeCancelForm(): void
    {
        $this->dispatch('close-modal', name: 'cancel-transaction-form');
        $this->reset(['cancelingId', 'cancelReason']);
    }

    protected function ledgerExportRows(bool $forExcel): array
    {
        $running = 0.0;

        return $this->customer->udhaarTransactions->reject(fn (UdhaarTransaction $transaction) => $transaction->isCancelled())->map(function (UdhaarTransaction $transaction) use (&$running, $forExcel) {
            $running += $transaction->signedAmount();
            $note = TableExportService::sanitizeCell($transaction->note ?? '');
            $enteredBy = TableExportService::sanitizeCell($transaction->user?->name ?? '—');

            $sign = $transaction->type->sign() > 0 ? '+' : '−';

            return $forExcel
                ? [TableExport::excelDate($transaction->transaction_date), $transaction->type->label(), (float) $transaction->signedAmount(), (float) $running, $note, $enteredBy]
                : [$transaction->transaction_date->format('d M Y'), $transaction->type->label(), $sign.' Rs '.number_format($transaction->amount, 2), 'Rs '.number_format(abs($running), 2), $note ?: '—', $enteredBy];
        })->values()->all();
    }

    protected function duesExportRows(bool $forExcel): array
    {
        return $this->duesForCustomer()->map(function (array $due) use ($forExcel) {
            $description = TableExportService::sanitizeCell($due['description']);

            return $forExcel
                ? [$due['sourceLabel'], $description, TableExport::excelDate($due['date']), (float) $due['amountDue']]
                : [$due['sourceLabel'], $description, $due['date']->format('d M Y'), 'Rs '.number_format($due['amountDue'], 2)];
        })->all();
    }

    protected function exportSections(bool $forExcel): array
    {
        $sections = [
            [
                'title' => ShopTerm::say('Udhaar Ledger'),
                'headers' => ['Date', 'Type', 'Amount', 'Running Balance', 'Note', 'Entered By'],
                'rows' => $this->ledgerExportRows($forExcel),
                'columnTypes' => ['date', 'string', 'currency', 'currency', 'string', 'string'],
            ],
            [
                'title' => 'Other Amounts Owed',
                'headers' => ['Source', 'Description', 'Date', 'Amount Due'],
                'rows' => $this->duesExportRows($forExcel),
                'columnTypes' => ['string', 'string', 'date', 'currency'],
            ],
        ];

        if (! $forExcel) {
            // The PDF view doesn't use columnTypes — trim it for clarity.
            return array_map(fn (array $s) => ['title' => $s['title'], 'headers' => $s['headers'], 'rows' => $s['rows']], $sections);
        }

        return $sections;
    }

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        return $this->guardExportSize(fn () => $exportService->toPdfSections(
            $this->customer->name.' — '.ShopTerm::say('Udhaar History'),
            Auth::user()->shop,
            'All records',
            $this->exportSections(forExcel: false),
        ));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        return $this->guardExportSize(fn () => $exportService->toExcelSections(
            $this->customer->name.' — '.ShopTerm::say('Udhaar History'),
            Auth::user()->shop,
            'All records',
            $this->exportSections(forExcel: true),
        ));
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('udhaar.index') }}" :back-label="ShopTerm::Udhaar->here()" :subtitle="$customer->phone">{{ $customer->name }} — {{ ShopTerm::say('Udhaar History') }}</x-ui.page-header>
    </x-slot>

    <x-party.tabs type="customer" :party="$customer" active="udhaar" />

    @php
        // Display only: the headline is already loans plus other dues (with()).
        // These split it back into its two parts so the figures add up on screen.
        $loanBalance = $rows->first(fn ($row) => true)['runningBalance'] ?? 0.0;
        $otherDue = $dues->sum('amountDue');
    @endphp

    <div class="mb-5 flex flex-wrap items-start justify-between gap-3">
        <div class="grid min-w-0 flex-1 grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
            <x-ui.stat
                label="Current Balance"
                value="Rs {{ number_format(abs($balance), 2) }}"
                :sub="match ($status) { 'due' => 'Due · everything they owe', 'advance' => 'Advance · paid ahead', default => 'Settled' }"
            />
            @if ($dues->isNotEmpty())
                <x-ui.stat :label="ShopTerm::say('Udhaar Loans')" value="Rs {{ number_format(abs($loanBalance), 2) }}" :sub="$loanBalance < 0 ? 'Advance, in the table below' : 'In the table below'" />
                <x-ui.stat label="Unpaid Sales & Services" value="Rs {{ number_format($otherDue, 2) }}" sub="Listed further down" />
            @endif
        </div>

        <div class="flex items-center gap-2">
            <x-ui.export-dropdown />
            <x-ui.button wire:click="openAddTransaction">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                </svg>
                Add Transaction
            </x-ui.button>
        </div>
    </div>

    <livewire:customers.share-and-remind :customer="$customer" :key="'share-'.$customer->id" />

    <h2 class="mb-3 text-base font-bold tracking-tight text-ink">{{ ShopTerm::say('Udhaar loans') }}</h2>

    @if ($rows->isEmpty())
        <x-ui.empty-state
            :title="ShopTerm::say('No udhaar loans yet')"
            :description="$dues->isNotEmpty() ? ShopTerm::say('Their balance above comes from the unpaid items further down. Record udhaar given or a repayment to start a loan history.') : ShopTerm::say('Record udhaar given or a repayment to start this customer\'s history.')"
        />
    @else
        <x-ui.table stack :headers="['Date', 'Type', 'Amount', 'Running Balance', 'Note', 'Entered By', '']">
            @foreach ($rows as $row)
                @php $transaction = $row['transaction']; @endphp
                <x-ui.table-row wire:key="udhaar-txn-{{ $transaction->id }}" @class(['opacity-50' => $transaction->isCancelled()])>
                    <x-ui.table-cell primary class="font-semibold text-ink">{{ $transaction->transaction_date->format('d M Y') }}</x-ui.table-cell>
                    <x-ui.table-cell label="Type">
                        <span class="text-ink-muted">{{ $transaction->type->label() }}</span>
                        @if ($transaction->isCancelled())
                            <x-ui.badge variant="danger">Cancelled</x-ui.badge>
                        @endif
                        @if ($transaction->reverses_transaction_id)
                            <span class="ui-sub">Reverses #{{ $transaction->reverses_transaction_id }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Amount" class="font-semibold {{ $transaction->type->sign() > 0 ? 'text-danger' : 'text-success' }}">
                        {{ $transaction->type->sign() > 0 ? '+' : '−' }} Rs {{ number_format($transaction->amount, 2) }}
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Running Balance" class="font-medium text-ink">
                        Rs {{ number_format(abs($row['runningBalance']), 2) }}
                        {{ $row['runningBalance'] < 0 ? '(advance)' : '' }}
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Note" class="max-w-[14rem] truncate" title="{{ $transaction->note }}">{{ $transaction->note ?? '—' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Entered By">{{ $transaction->user?->name ?? '—' }}</x-ui.table-cell>
                    <x-ui.table-cell actions align="right">
                        @if ($transaction->isActionable())
                            <x-ui.row-actions label="Actions for the {{ $transaction->transaction_date->format('d M Y') }} entry">
                                <x-ui.menu-item wire:click="openEdit({{ $transaction->id }})">Edit</x-ui.menu-item>
                                <x-ui.menu-item
                                    wire:click="reverse({{ $transaction->id }})"
                                    confirm="Reverse this {{ strtolower($transaction->type->label()) }} of Rs {{ number_format($transaction->amount, 2) }}? This creates an offsetting entry — nothing is edited or deleted."
                                    confirm-label="Reverse"
                                >Reverse</x-ui.menu-item>
                                <x-ui.menu-divider />
                                <x-ui.menu-item danger wire:click="openCancel({{ $transaction->id }})">Cancel</x-ui.menu-item>
                            </x-ui.row-actions>
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
    @endif

    @if ($dues->isNotEmpty())
        <div class="mt-8">
            <h2 class="text-base font-bold tracking-tight text-ink">Other Amounts Owed</h2>
            <p class="mb-3 mt-0.5 max-w-3xl text-sm text-ink-faint">Unpaid bills and services, separate from {{ ShopTerm::say('the udhaar loan balance above') }}. Each item is its own transaction, settled on its own.</p>

            <x-ui.table stack :headers="['Description', 'Source', 'Date', 'Amount Due', '']">
                @foreach ($dues as $due)
                    <x-ui.table-row wire:key="due-{{ $due['source'] }}-{{ $due['id'] }}">
                        <x-ui.table-cell primary class="font-semibold text-ink">
                            {{ $due['description'] }}
                            @if ($due['note'] ?? null)
                                <span @class(['ui-sub', 'text-danger' => $due['overdue'] ?? false]) data-installment-note>{{ $due['note'] }}</span>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Source">
                            <x-ui.badge :variant="($due['overdue'] ?? false) ? 'danger' : 'neutral'">{{ $due['sourceLabel'] }}</x-ui.badge>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Date">{{ $due['date']->format('d M Y') }}</x-ui.table-cell>
                        <x-ui.table-cell label="Amount Due" class="font-semibold text-ink">Rs {{ number_format($due['amountDue'], 2) }}</x-ui.table-cell>
                        <x-ui.table-cell actions align="right">
                            <x-ui.button size="sm" variant="secondary" wire:click="openSettleDue('{{ $due['source'] }}', {{ $due['id'] }})">
                                Record Payment
                            </x-ui.button>
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
        </div>
    @endif

    <x-ui.modal name="settle-due-form" max-width="sm">
        <form wire:submit="submitDueSettlement" class="p-6">
            <h2 class="text-lg font-bold text-ink">Record Payment</h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Amount Paid Now" name="dueSettleAmount" for="dueSettleAmount" required>
                    <x-ui.input wire:model="dueSettleAmount" id="dueSettleAmount" type="number" min="0.01" step="0.01" autofocus />
                </x-ui.field>

                {{-- A Wallet Load's money always arrives the same way (cash for Cash In, its own account for Cash Out). --}}
                @if ($settlingSource !== 'wallet_load')
                    <x-sales.payment-method-picker :accounts="$this->paymentAccounts()" :value="$paymentMethod" amount="dueSettleAmount" />
                @endif
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeDueSettlement">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="submitDueSettlement">
                    Save Payment
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="transaction-form" max-width="sm">
        <form wire:submit="save" class="p-6">
            <h2 class="text-lg font-bold text-ink">Add Transaction</h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Type" name="type" for="type" required>
                    <x-ui.select wire:model="type" id="type">
                        <option value="given">{{ ShopTerm::say('Udhaar Given') }}</option>
                        <option value="repayment">Repayment</option>
                    </x-ui.select>
                </x-ui.field>

                <x-ui.field label="Amount" name="amount" for="amount" required>
                    <x-ui.input wire:model="amount" id="amount" type="number" min="0.01" step="0.01" class="text-lg" autofocus />
                </x-ui.field>
                <x-ledger.paid-from :value="$paidFrom" label="Cash or Account" blank="Not recorded" />

                <x-ui.field label="Date" name="transaction_date" for="transaction_date" required>
                    <x-ui.input wire:model="transaction_date" id="transaction_date" type="date" />
                </x-ui.field>

                <x-ui.field label="Note" name="note" for="note">
                    <x-ui.input wire:model="note" id="note" />
                </x-ui.field>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeForm">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                    Save
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="edit-transaction-form" max-width="sm">
        <form wire:submit="saveEdit" class="p-6">
            <h2 class="text-lg font-bold text-ink">Edit Transaction</h2>

            <div class="mt-5 space-y-5">
                <x-ui.field label="Type" name="editType" for="editType" required>
                    <x-ui.select wire:model="editType" id="editType">
                        <option value="given">{{ ShopTerm::say('Udhaar Given') }}</option>
                        <option value="repayment">Repayment</option>
                    </x-ui.select>
                </x-ui.field>

                <x-ui.field label="Amount" name="editAmount" for="editAmount" required>
                    <x-ui.input wire:model="editAmount" id="editAmount" type="number" min="0.01" step="0.01" class="text-lg" />
                </x-ui.field>

                <x-ui.field label="Date" name="editTransactionDate" for="editTransactionDate" required>
                    <x-ui.input wire:model="editTransactionDate" id="editTransactionDate" type="date" />
                </x-ui.field>

                <x-ui.field label="Note" name="editNote" for="editNote">
                    <x-ui.input wire:model="editNote" id="editNote" />
                </x-ui.field>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeEditForm">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveEdit">
                    Save Changes
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-transaction-form" max-width="sm">
        <form wire:submit="cancelTransaction" class="p-6">
            <h2 class="text-lg font-bold text-ink">Cancel This Transaction?</h2>
            <p class="mt-2 text-sm text-ink-muted">
                This transaction will be marked <strong>Cancelled</strong>. It will no longer count toward this customer's balance, but stays visible in the ledger for the record. This cannot be undone.
            </p>

            <div class="mt-5">
                <x-ui.field label="Reason" name="cancelReason" for="cancelReason">
                    <x-ui.input wire:model="cancelReason" id="cancelReason" />
                </x-ui.field>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="closeCancelForm">
                    Keep Transaction
                </x-ui.button>

                <x-ui.button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="cancelTransaction">
                    Cancel Transaction
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <livewire:shop-accounts.quick-create />
</div>
