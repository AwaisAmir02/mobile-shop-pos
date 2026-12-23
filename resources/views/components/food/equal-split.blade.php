@props(['equal', 'figures', 'accounts', 'tipsOn'])
@use('App\Actions\FoodEqualSplits')

{{-- Split equally in the bill dialog (App\Livewire\Concerns\SplitsFoodBillEqually): one bill, its total paid in equal parts. --}}
<div class="space-y-3" data-equal-split>
    <div class="grid gap-2 sm:grid-cols-3">
        <x-ui.field label="People" name="equal.parts" for="equalParts">
            <x-ui.input wire:model.live.debounce.300ms="equal.parts" id="equalParts" type="number" min="2" max="{{ FoodEqualSplits::MAX_PARTS }}" step="1" />
        </x-ui.field>
        <x-ui.field label="Discount (Rs)" name="equal.discount" for="equalDiscount">
            <x-ui.input wire:model.live.debounce.400ms="equal.discount" id="equalDiscount" type="number" min="0" step="1" />
        </x-ui.field>
        @if ($tipsOn)
            <x-ui.field label="Tip (Rs)" name="equal.tip" for="equalTip"><x-ui.input wire:model.live.debounce.400ms="equal.tip" id="equalTip" type="number" min="0" step="1" /></x-ui.field>
        @endif
    </div>
    @if ($figures)
        <dl class="space-y-0.5 rounded-lg bg-surface-sunken px-3 py-2 text-sm" data-equal-figures>
            <div class="flex justify-between text-ink-muted"><dt>Items</dt><dd>Rs {{ number_format($figures['items'], 2) }}</dd></div>
            @if ($figures['discount'] > 0)<div class="flex justify-between text-ink-muted"><dt>Discount</dt><dd>− Rs {{ number_format($figures['discount'], 2) }}</dd></div>@endif
            @if ($figures['service_charge'] > 0)<div class="flex justify-between text-ink-muted"><dt>Service charge</dt><dd>Rs {{ number_format($figures['service_charge'], 2) }}</dd></div>@endif
            @if ($figures['tax_amount'] > 0)
                @php($taxLabel = 'Sales tax '.rtrim(rtrim(number_format((float) $figures['tax_rate'], 2), '0'), '.').'%'.($figures['tax_inclusive'] ? ' (in prices)' : ''))
                <div class="flex justify-between text-ink-muted"><dt>{{ $taxLabel }}</dt><dd>Rs {{ number_format($figures['tax_amount'], 2) }}</dd></div>
            @endif
            @if ($figures['delivery'] > 0)<div class="flex justify-between text-ink-muted"><dt>Delivery</dt><dd>Rs {{ number_format($figures['delivery'], 2) }}</dd></div>@endif
            @if ($figures['tip'] > 0)<div class="flex justify-between text-ink-muted"><dt>Tip</dt><dd>Rs {{ number_format($figures['tip'], 2) }}</dd></div>@endif
            @if ($figures['deposit'] > 0)<div class="flex justify-between text-ink-muted"><dt>Booking deposit</dt><dd>− Rs {{ number_format($figures['deposit'], 2) }}</dd></div>@endif
            <div class="flex justify-between border-t border-line pt-1 font-bold text-ink"><dt>To pay</dt><dd>Rs {{ number_format($figures['due'], 2) }}</dd></div>
        </dl>
        <x-ui.error :messages="$errors->get('equal.parts')" />
        <ul class="grid gap-2 sm:grid-cols-2" data-equal-parts>
            @foreach ($figures['parts'] as $i => $amount)
                <li wire:key="equal-part-{{ $i }}" class="rounded-lg border border-line px-3 py-2" data-equal-part="{{ $i }}">
                    <div class="flex items-center justify-between text-sm"><span
                        class="font-semibold text-ink">Person {{ $i + 1 }}</span><span class="font-bold text-ink" data-part-amount>Rs {{ number_format($amount, 2) }}</span></div>
                    <select wire:model.live="equal.methods.{{ $i }}" aria-label="Person {{ $i + 1 }} pays by"
                        class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="{{ FoodEqualSplits::CASH }}">Cash</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">Card / wallet: {{ $account->name }}</option>
                        @endforeach
                        <option value="{{ FoodEqualSplits::UNPAID }}">Not paid now</option>
                    </select>
                    <x-ui.error :messages="$errors->get('equal.methods.'.$i)" />
                </li>
            @endforeach
        </ul>
        @php($odd = count(array_unique($figures['parts'])) > 1 ? ' (the odd paisa on the last)' : '')
        <p class="text-xs text-ink-faint">One bill for the whole table, paid in {{ count($figures['parts']) }} equal parts{{ $odd }}. Each part is its own payment.</p>
    @endif
    <div class="flex justify-end gap-3">
        <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bill-order' })">Cancel</x-ui.button>
        <x-ui.button wire:click="billEqually" data-confirm-equal-bill>Bill, split {{ count($figures['parts'] ?? []) }} ways</x-ui.button>
    </div>
</div>
