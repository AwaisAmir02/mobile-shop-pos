{{-- What else a factory's run made (RecordsByproducts); $byproductChoices from the screen. --}}
<div class="space-y-2" data-byproducts>
    @if ($byproducts !== [])
        <p class="text-xs font-semibold text-ink-muted">By-products <span class="font-normal text-ink-faint">· each into stock at what one sells for; that comes off the main product's cost</span></p>
        <x-ui.error :messages="$errors->get('byproducts')" />
        @foreach ($byproducts as $i => $row)
            <div class="grid grid-cols-12 gap-2" wire:key="byproduct-{{ $i }}">
                <select wire:model.live="byproducts.{{ $i }}.product_id" aria-label="By-product"
                    class="col-span-12 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($byproductChoices as $choice)
                        <option value="{{ $choice->id }}">{{ $choice->name }} ({{ $choice->unit->symbol() ?: 'pcs' }})</option>
                    @endforeach
                </select>
                <x-ui.input wire:model="byproducts.{{ $i }}.quantity" class="col-span-5" type="number" min="0" step="any" aria-label="How much" placeholder="Qty" />
                <div class="col-span-7 flex gap-1">
                    <x-ui.input wire:model="byproducts.{{ $i }}.value" type="number" min="0" step="0.01" aria-label="Value of one" placeholder="Rs each" />
                    <button type="button" wire:click="removeByproduct({{ $i }})" class="px-1 text-ink-faint hover:text-danger" aria-label="Remove">×</button>
                </div>
                <x-ui.error class="col-span-12"
                    :messages="array_merge($errors->get('byproducts.'.$i.'.product_id'), $errors->get('byproducts.'.$i.'.quantity'), $errors->get('byproducts.'.$i.'.value'))" />
            </div>
        @endforeach
    @endif
    <x-ui.button type="button" size="sm" variant="ghost" wire:click="addByproduct" data-add-byproduct>Add a by-product</x-ui.button>
</div>
