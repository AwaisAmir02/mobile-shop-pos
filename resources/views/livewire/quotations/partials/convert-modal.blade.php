{{-- Accepting a quotation: what it becomes, and for a foreign one the exchange rate it is booked at. --}}
@php($foreign = $converting?->currency)
<x-ui.modal name="quotation-convert" max-width="md">
    <form wire:submit="convert" class="space-y-4 p-6" data-quotation-convert>
        <h2 class="text-lg font-bold text-ink">Accept {{ $converting?->reference() }}</h2>
        <x-ui.field label="Turn it into" name="convertTo" for="convertTo">
            <select wire:model.live="convertTo" id="convertTo" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="sale">A sale: bill it now</option>
                @if ($booksOrders && ! $foreign)
                    <option value="sales_order">A sales order: deliver later</option>
                @endif
                @if ($runsProjects)
                    <option value="project">A project: bill it milestone by milestone</option>
                @endif
            </select>
        </x-ui.field>
        @if ($foreign && $convertTo !== 'sales_order')
            <x-ui.field label="Exchange rate" name="exchangeRate" for="convertRate" :help="'Rupees for 1 '.$foreign->value.($convertTo === 'project' ? ', expected' : ', today')">
                <x-ui.input wire:model="exchangeRate" id="convertRate" type="number" min="0" step="0.0001" data-convert-rate />
            </x-ui.field>
        @endif
        @if ($convertTo === 'sale' && $foreign)
            <p class="text-sm text-ink-muted" data-foreign-sale-note>
                It is billed in rupees at this rate, with no sales tax, and the bill keeps its {{ $converting->money($converting->netTotal()) }}.
                Record what they pay in {{ $foreign->value }} on the bill.
            </p>
        @elseif ($convertTo === 'sale')
            <p class="text-sm text-ink-muted">Products leave stock at the quoted prices, and your sales tax is added on the bill.</p>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Paid now (Rs)" name="amountPaid" for="convertPaid" help="Leave empty to bill it on their account">
                    <x-ui.input wire:model="amountPaid" id="convertPaid" type="number" min="0" step="0.01" />
                </x-ui.field>
                <x-ui.field label="Paid by" name="paidInto" for="convertPaidInto">
                    <select wire:model="paidInto" id="convertPaidInto" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
        @elseif ($convertTo === 'project')
            <p class="text-sm text-ink-muted">Each line becomes a milestone, billed when you reach it{{ $foreign ? ', in '.$foreign->value : '' }}.</p>
            <x-ui.field label="Project name" name="projectName" for="convertProjectName" help="Optional"><x-ui.input wire:model="projectName" id="convertProjectName" /></x-ui.field>
        @else
            <p class="text-sm text-ink-muted">The products are held for the customer until the order is delivered.</p>
        @endif
        <x-ui.error :messages="array_merge($errors->get('convert'), $errors->get('amountPaid'))" />
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'quotation-convert' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Accept</x-ui.button>
        </div>
    </form>
</x-ui.modal>
