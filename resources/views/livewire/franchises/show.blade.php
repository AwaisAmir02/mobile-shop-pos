<?php

use App\Actions\Franchises;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\Franchise;
use App\Services\FranchiseStatementPdfService;
use App\Services\ParcelListCsvService;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** One franchise's running account (Courier Network N2): each share it earned and each payment, with a statement for both sides. */
new #[Layout('layouts.app')] #[Title('Franchise')] class extends Component
{
    use ChoosesPaymentSource, Toasts, WithPagination;

    public Franchise $franchise;

    public string $from = '';
    public string $to = '';
    public string $amount = '';
    public string $date = '';
    public string $note = '';

    public function mount(): void
    {
        $this->to = BatchExpiry::today();
        $this->from = substr($this->to, 0, 8).'01';
    }

    public function updated(string $name): void
    {
        if ($name === 'from' || $name === 'to') {
            $this->resetPage();
        }
    }

    public function open(string $modal): void
    {
        $this->amount = $modal === 'franchise-pay' ? (string) max(0, $this->franchise->balance()) : '';
        $this->date = BatchExpiry::today();
        $this->reset('note');
        $this->paidFrom = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal);
    }

    public function pay(): void
    {
        $this->attempt(fn () => Franchises::pay($this->franchise, ['amount' => $this->amount, 'date' => $this->date, 'note' => $this->note], $this->paidFromParts(), Auth::id()), 'Payment saved. It is in your expenses.', 'franchise-pay');
    }

    public function adjust(): void
    {
        $this->attempt(fn () => Franchises::adjust($this->franchise, ['amount' => $this->amount, 'date' => $this->date, 'note' => $this->note], Auth::id()), 'Saved.', 'franchise-adjust');
    }

    public function cancelEntry(int $id): void
    {
        $this->attempt(fn () => Franchises::cancelEntry($this->franchise->entries()->findOrFail($id), Auth::id()), 'Cancelled.');
    }

    public function end(): void
    {
        $this->attempt(fn () => Franchises::end($this->franchise), $this->franchise->branch->name.' is your own branch after today.');
        $this->franchise->refresh();
    }

    public function print(FranchiseStatementPdfService $pdf)
    {
        [$from, $to] = $this->period();

        return $pdf->download($this->franchise, $from, $to);
    }

    public function csv(ParcelListCsvService $files)
    {
        [$from, $to] = $this->period();

        return $files->franchise($this->franchise, $from, $to);
    }

    protected function attempt(\Closure $action, string $done, ?string $modal = null): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            if ($modal === null) {
                $this->toastError(collect($e->errors())->flatten()->first());
            } else {
                foreach ($e->errors() as $key => $messages) {
                    $this->addError($key, $messages[0]);
                }
            }

            return;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($done);
    }

    /** @return array{0: string, 1: string} whatever is in the boxes, made into a real period */
    protected function period(): array
    {
        $day = fn (string $value, string $else) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : $else;
        $from = $day($this->from, $this->franchise->started_on->toDateString());
        $to = $day($this->to, BatchExpiry::today());

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    public function with(): array
    {
        [$from, $to] = $this->period();
        $shopId = $this->franchise->shop_id;
        $inPeriod = fn () => $this->franchise->entries()->where('entry_date', '>=', $from)->where('entry_date', '<=', $to);
        $totals = $inPeriod()->whereNull('cancelled_at')->selectRaw('type, SUM(amount) as total, COUNT(*) as lines_count')->groupBy('type')->toBase()->get()->keyBy('type');

        return [
            'balance' => $this->franchise->balance(),
            'headOffice' => CourierNetwork::atHeadOffice($shopId),
            'entries' => $inPeriod()->with(['consignment', 'expense'])->latest('entry_date')->latest('id')->paginate(50),
            'earned' => round((float) ($totals['booking']->total ?? 0) + (float) ($totals['delivery']->total ?? 0), 2),
            'paid' => round(-(float) ($totals['payment']->total ?? 0), 2),
            'officeAccounts' => CourierNetwork::officeAccounts($shopId),
        ];
    }
}; ?>

@php($money = fn (float $value) => ($value < 0 ? '− ' : '').'Rs '.number_format(abs($value), 2))
<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('franchises.index') }}" back-label="Franchises" :subtitle="$franchise->owner_name.' · '.$franchise->termsLabel()">{{ $franchise->branch->name }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2" data-page-actions>
        @if ($franchise->ended_on)<x-ui.badge variant="neutral">{{ $franchise->hasEnded() ? 'Ended' : 'Ends' }} {{ $franchise->ended_on->format('d M Y') }}</x-ui.badge>@endif
        <span class="grow"></span>
        <x-ui.button variant="secondary" wire:click="csv">Download CSV</x-ui.button>
        <x-ui.button variant="secondary" wire:click="print">Print Statement</x-ui.button>
        @if ($headOffice)
            <x-ui.button variant="secondary" wire:click="open('franchise-adjust')">Add Correction</x-ui.button>
            <x-ui.button wire:click="open('franchise-pay')">Pay Franchise</x-ui.button>
        @endif
    </div>

    <x-ui.stat-row>
        <x-ui.stat :label="$headOffice ? 'Owed to them now' : 'Owed to you now'" :value="$money($balance)" tone="brand" :sub="$balance < 0 ? 'Paid for parcels reopened since. It comes off what they earn next.' : ''" />
        <x-ui.stat label="Earned in this period" :value="$money($earned)" />
        <x-ui.stat label="Paid in this period" :value="$money($paid)" />
    </x-ui.stat-row>

    <x-ui.filter-bar :active="0"><x-ui.date-range /></x-ui.filter-bar>

    @if ($entries->isEmpty())
        <x-ui.empty-state title="Nothing in this period" description="A share is added here as each parcel this branch booked or delivers is delivered." />
    @else
        <x-ui.table :headers="['Date', 'What', 'Charge, no COD fee', 'Amount', '']" data-franchise-entries>
            @foreach ($entries as $entry)
                <tr wire:key="entry-{{ $entry->id }}" @class(['opacity-60' => $entry->isCancelled()])>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $entry->entry_date->format('d M Y') }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $entry->type->label() }}@if ($entry->isCancelled()) <x-ui.badge variant="danger">Cancelled</x-ui.badge>@endif<span class="block text-xs text-ink-faint">@if ($entry->consignment)<a href="{{ route('parcels.show', $entry->consignment) }}" wire:navigate class="text-link">{{ $entry->consignment->tracking_number }}</a>, {{ $entry->consignment->city_name }}@endif{{ $entry->note }}</span></td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink-muted">{{ $entry->base_amount !== null ? number_format((float) $entry->base_amount, 2) : '—' }}</td>
                    <td class="px-4 py-2.5 text-sm font-semibold tabular-nums text-ink">{{ $money((float) $entry->amount) }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">@if ($headOffice && ! $entry->isCancelled() && ! $entry->type->isShare())<x-ui.button size="sm" variant="ghost" wire:click="cancelEntry({{ $entry->id }})" confirm="{{ $entry->expense ? 'Cancel this payment? Its expense is cancelled too.' : 'Cancel this correction?' }}" confirm-label="Cancel It">Cancel</x-ui.button>@endif</td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $entries->links() }}</div>
    @endif

    @if ($headOffice && $franchise->ended_on === null)
        <p class="mt-6 text-sm text-ink-muted">Taking this branch back? <x-ui.button size="sm" variant="ghost" wire:click="end" confirm="End this franchise? From tomorrow {{ $franchise->branch->name }} is your own branch and earns no share. What you owe them stays here to be paid." confirm-label="End Franchise">End Franchise</x-ui.button></p>
    @endif

    @if ($headOffice)
        <x-ui.modal name="franchise-pay" max-width="md">
            <form wire:submit="pay" class="space-y-4 p-6" data-franchise-pay>
                <h2 class="text-lg font-bold text-ink">Pay {{ $franchise->branch->name }}</h2>
                @if ($franchise->payout_details)<p class="text-sm text-ink-muted">Into {{ $franchise->payout_details }}</p>@endif
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Amount" name="amount" for="payAmount" :help="'Owed: Rs '.number_format(max(0, $balance), 2)"><x-ui.input wire:model="amount" id="payAmount" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Paid from" name="paidFrom" for="payFrom"><select wire:model="paidFrom" id="payFrom" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link"><option value="cash">Cash in hand</option>@foreach ($officeAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Date" name="date" for="payDate"><x-ui.input wire:model="date" id="payDate" type="date" /></x-ui.field>
                    <x-ui.field label="Note" name="note" for="payNote" help="Optional, like a transfer number"><x-ui.input wire:model="note" id="payNote" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'franchise-pay' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
        <x-ui.modal name="franchise-adjust" max-width="md">
            <form wire:submit="adjust" class="space-y-4 p-6" data-franchise-adjust>
                <h2 class="text-lg font-bold text-ink">Add a correction</h2>
                <p class="text-sm text-ink-muted">For anything besides parcels: a lost parcel they cover, stationery, a bonus. No money moves until you pay them.</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Amount" name="amount" for="adjAmount" help="With a minus to take it off"><x-ui.input wire:model="amount" id="adjAmount" type="number" step="0.01" /></x-ui.field>
                    <x-ui.field label="Date" name="date" for="adjDate"><x-ui.input wire:model="date" id="adjDate" type="date" /></x-ui.field>
                </div>
                <x-ui.field label="What for" name="note" for="adjNote" help="The franchise sees this"><x-ui.input wire:model="note" id="adjNote" /></x-ui.field>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'franchise-adjust' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
