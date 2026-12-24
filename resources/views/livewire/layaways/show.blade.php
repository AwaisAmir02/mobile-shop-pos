<?php

use App\Actions\Layaways;
use App\Livewire\Concerns\Toasts;
use App\Models\Layaway;
use App\Models\ShopAccount;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One layaway (App\Actions\Layaways): what's held, the deposits paid so far,
 * another deposit, pickup (billed with the deposits used on it), or letting
 * it go with the deposits refunded or kept.
 */
new #[Layout('layouts.app')] #[Title('Layaway')] class extends Component
{
    use Toasts;

    public Layaway $layaway;

    public string $depositAmount = '';
    public string $depositMethod = 'cash';
    public string $payMethod = 'cash';
    public string $cancelChoice = 'refund';
    public string $refundMethod = 'cash';

    public function mount(Layaway $layaway): void
    {
        $this->layaway = $layaway;
    }

    public function addDeposit(): void
    {
        $this->validate(['depositAmount' => ['required', 'numeric', 'gt:0', 'max:99999999']], [], ['depositAmount' => 'deposit']);

        try {
            Layaways::addDeposit(
                $this->layaway->fresh(),
                (float) $this->depositAmount,
                is_numeric($this->depositMethod) ? 'account' : 'cash',
                is_numeric($this->depositMethod) ? (int) $this->depositMethod : null,
                Auth::id(),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset('depositAmount');
        $this->toastSuccess('Deposit received.');
    }

    public function pickUp(): void
    {
        $layaway = $this->layaway->fresh(['lines', 'deposits']);
        $method = $this->payMethod === 'unpaid' ? null : (is_numeric($this->payMethod) ? 'account' : 'cash');

        try {
            $sale = Layaways::pickUp(
                $layaway,
                max(0, $layaway->total() - $layaway->deposited()),
                $method,
                is_numeric($this->payMethod) ? (int) $this->payMethod : null,
                Auth::id(),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'layaway-pickup');
        $this->toastSuccess('Picked up and billed as '.$sale->invoiceNumber().'.');
        $this->redirectRoute('sales.show', $sale, navigate: true);
    }

    public function cancelLayaway(): void
    {
        try {
            Layaways::cancel(
                $this->layaway,
                $this->cancelChoice === 'keep',
                is_numeric($this->refundMethod) ? 'account' : 'cash',
                is_numeric($this->refundMethod) ? (int) $this->refundMethod : null,
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'layaway-cancel');
        $this->layaway = $this->layaway->fresh();
        $this->toastSuccess('Layaway cancelled; the items are free to sell.');
    }

    public function with(): array
    {
        $layaway = $this->layaway->fresh(['customer', 'lines', 'deposits', 'sale']);

        return [
            'current' => $layaway,
            'total' => $layaway->total(),
            'deposited' => $layaway->deposited(),
            'balance' => round(max(0, $layaway->total() - $layaway->deposited()), 2),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('layaways.index') }}" back-label="Layaway"
            :subtitle="collect([$current->customer?->name, $current->customer?->phone, $current->hold_until ? 'Held until '.$current->hold_until->format('d M Y') : null])->filter()->implode(' · ')">
            {{ $current->reference() }}
        </x-ui.page-header>
    </x-slot>

    <x-ui.stat-row>
        <x-ui.stat label="Total" value="Rs {{ number_format($total, 2) }}" />
        <x-ui.stat label="Deposited" value="Rs {{ number_format($deposited, 2) }}" />
        <x-ui.stat label="Left to pay" value="Rs {{ number_format($balance, 2) }}" :sub="$current->status->label()" />
    </x-ui.stat-row>

    @if ($current->isOpen())
        <div class="mb-4 flex flex-wrap justify-end gap-2">
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'layaway-cancel' })" data-layaway-cancel>Let it go</x-ui.button>
            <x-ui.button x-on:click="$dispatch('open-modal', { name: 'layaway-pickup' })" data-layaway-pickup>Pick up & bill</x-ui.button>
        </div>
    @elseif ($current->sale)
        <p class="mb-4 text-sm text-ink-muted">Picked up on {{ $current->collected_at?->format('d M Y') }}:
            <a href="{{ route('sales.show', $current->sale) }}" wire:navigate class="font-semibold text-link">{{ $current->sale->invoiceNumber() }}</a></p>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Held items" class="lg:col-span-2" :padding="false" data-layaway-items>
            <ul class="divide-y divide-line">
                @foreach ($current->lines as $line)
                    <li wire:key="line-{{ $line->id }}" class="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                        <span class="text-ink">{{ $line->product_name }} <span class="text-ink-faint">× {{ Quantity::normalize($line->quantity) }}</span></span>
                        <span class="tabular-nums text-ink">Rs {{ number_format($line->lineTotal(), 2) }}</span>
                    </li>
                @endforeach
            </ul>
            @if ($current->note)
                <p class="border-t border-line px-5 py-3 text-sm text-ink-muted">{{ $current->note }}</p>
            @endif
        </x-ui.card>

        <x-ui.card title="Deposits" data-layaway-deposits>
            @if ($current->deposits->isEmpty())
                <p class="text-sm text-ink-faint">No deposit yet.</p>
            @else
                <ul class="divide-y divide-line text-sm">
                    @foreach ($current->deposits as $deposit)
                        <li wire:key="deposit-{{ $deposit->id }}" class="flex justify-between gap-3 py-2">
                            <span class="text-ink-muted">{{ $deposit->number() }} · {{ $deposit->received_on->format('d M') }}</span>
                            <span class="tabular-nums text-ink">Rs {{ number_format((float) $deposit->amount, 2) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($current->isOpen() && $balance > 0)
                <form wire:submit="addDeposit" class="mt-4 space-y-3 border-t border-line pt-4">
                    <x-ui.field label="Another deposit (Rs)" name="depositAmount" for="layawayMoreDeposit">
                        <x-ui.input wire:model="depositAmount" id="layawayMoreDeposit" type="number" min="1" step="1" />
                    </x-ui.field>
                    <x-ui.field label="Paid by" name="depositMethod" for="layawayMoreDepositMethod">
                        <select wire:model="depositMethod" id="layawayMoreDepositMethod"
                            class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="cash">Cash</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                    <x-ui.button type="submit" variant="secondary" class="w-full" data-add-deposit>Receive deposit</x-ui.button>
                </form>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="layaway-pickup" max-width="sm">
        <form wire:submit="pickUp" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Pick up {{ $current->reference() }}</h2>
            <p class="text-sm text-ink-muted">The items are billed at Rs {{ number_format($total, 0) }}; the deposits pay Rs {{ number_format($deposited, 0) }} of it.</p>
            @if ($balance > 0)
                <x-ui.field label="The rest (Rs {{ number_format($balance, 0) }}) is paid by" name="payMethod" for="layawayPayMethod">
                    <select wire:model="payMethod" id="layawayPayMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">Card / wallet: {{ $account->name }}</option>
                        @endforeach
                        <option value="unpaid">On their account</option>
                    </select>
                </x-ui.field>
            @endif
            <x-ui.error :messages="$errors->get('amountPaid')" />
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'layaway-pickup' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Pick up & bill</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="layaway-cancel" max-width="sm">
        <form wire:submit="cancelLayaway" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Let {{ $current->reference() }} go</h2>
            <p class="text-sm text-ink-muted">The items go back on sale.@if ($deposited > 0) The Rs {{ number_format($deposited, 0) }} deposited is:@endif</p>
            @if ($deposited > 0)
                <x-ui.segmented name="cancelChoice" wire:model.live="cancelChoice" :options="['refund' => 'Refunded', 'keep' => 'Kept by the shop']" label="Deposit" />
                @if ($cancelChoice === 'refund')
                    <x-ui.field label="Refunded by" name="refundMethod" for="layawayRefundMethod">
                        <select wire:model="refundMethod" id="layawayRefundMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="cash">Cash</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                @endif
            @endif
            <x-ui.error :messages="$errors->get('refundAmount')" />
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'layaway-cancel' })">Back</x-ui.button>
                <x-ui.button type="submit" variant="danger">Let it go</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
