@props(['billTotal', 'procedures', 'billLabs', 'paymentAccounts', 'paymentMethod', 'billOnAdmission' => null])

{{-- The OPD and ER bill (Livewire\Concerns\BillsVisits): consultation, procedures and the visit's unbilled tests. --}}
<x-ui.modal name="bill-visit" max-width="lg">
    <form wire:submit="bill" class="space-y-4 p-6" data-bill-visit>
        <h2 class="text-lg font-bold text-ink">Bill the visit</h2>
        <p class="text-sm text-ink-muted">The consultation is on the bill at its fee (the doctor's, or the emergency fee in the ER).</p>
        @if ($billLabs->isNotEmpty())
            <p class="text-sm text-ink-muted">Tests on it too: {{ $billLabs->pluck('test_name')->join(', ') }}.</p>
        @endif
        @if ($procedures->isNotEmpty())
            <x-ui.field label="Procedures done in the room" name="procedureIds" for="procedureIds">
                <div class="max-h-40 space-y-1 overflow-y-auto rounded-lg border border-line p-2">
                    @foreach ($procedures as $item)
                        <label class="flex items-center justify-between gap-2 text-sm">
                            <span><input type="checkbox" wire:model.live="procedureIds" value="{{ $item->id }}" class="mr-2 rounded border-line-strong">{{ $item->name }}</span>
                            <span class="text-ink-faint">Rs {{ number_format((float) $item->price) }}</span>
                        </label>
                    @endforeach
                </div>
            </x-ui.field>
        @endif
        @if ($billOnAdmission)
            <x-ui.field label="Discount" name="billDiscount" for="billDiscount"><x-ui.input type="number" step="0.01" min="0" wire:model="billDiscount" id="billDiscount" /></x-ui.field>
            <p class="text-sm" data-bill-on-admission>Total <strong>Rs {{ number_format($billTotal, 2) }}</strong>, on admission {{ $billOnAdmission }}'s running bill, settled at discharge.</p>
        @else
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Discount" name="billDiscount" for="billDiscount"><x-ui.input type="number" step="0.01" min="0" wire:model="billDiscount" id="billDiscount" /></x-ui.field>
                <x-ui.field label="Paid now" name="billPaid" for="billPaid"><x-ui.input type="number" step="0.01" min="0" wire:model="billPaid" id="billPaid" /></x-ui.field>
            </div>
            <x-sales.payment-method-picker :accounts="$paymentAccounts" :value="$paymentMethod" amount="billPaid" />
            <p class="text-sm">Total <strong>Rs {{ number_format($billTotal, 2) }}</strong>. What isn't paid now goes on the payer's dues.</p>
        @endif
        <x-ui.error :messages="$errors->get('visit')" />
        <div class="flex justify-end gap-2">
            <x-ui.button variant="secondary" type="button" x-on:click="$dispatch('close-modal', { name: 'bill-visit' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Bill</x-ui.button>
        </div>
    </form>
</x-ui.modal>
