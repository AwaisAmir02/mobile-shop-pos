{{-- The products a service uses up each time (EditsServiceProducts), taken from stock when it is billed. --}}
<div class="space-y-2 border-t border-line pt-4" data-products-used>
    <p class="text-sm font-semibold text-ink">
        Products used <span class="font-normal text-ink-faint">(optional: taken from stock each time it's billed)</span>
    </p>
    @foreach ($productsUsed as $i => $row)
        <div class="grid grid-cols-12 gap-2" wire:key="product-used-{{ $i }}">
            <select wire:model.live="productsUsed.{{ $i }}.product_id" aria-label="Product"
                class="col-span-7 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="">Choose a product…</option>
                @foreach ($stockProducts as $product)
                    <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->unit->symbol() ?: 'pcs' }})</option>
                @endforeach
            </select>
            <x-ui.input wire:model.live.debounce.400ms="productsUsed.{{ $i }}.quantity" type="number" min="0" step="0.001" aria-label="Quantity" placeholder="0.05" class="col-span-3" />
            <button type="button" wire:click="removeProductUsed({{ $i }})" class="col-span-2 text-sm font-semibold text-danger hover:underline">Remove</button>
            <x-ui.error class="col-span-12" :messages="array_merge($errors->get('productsUsed.'.$i.'.product_id'), $errors->get('productsUsed.'.$i.'.quantity'))" />
        </div>
    @endforeach
    <div class="flex flex-wrap items-center justify-between gap-2">
        <x-ui.button size="sm" variant="ghost" wire:click="addProductUsed" data-add-product-used>Add a product</x-ui.button>
        @if ($productsUsed !== [] && ($cost = $this->productsUsedCost()) > 0)
            <p class="text-xs text-ink-faint" data-products-used-cost>About Rs {{ number_format($cost, 2) }} of products each time, at their latest cost.</p>
        @endif
    </div>
</div>
