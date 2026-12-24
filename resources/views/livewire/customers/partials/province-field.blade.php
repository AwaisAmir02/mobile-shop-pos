{{-- A business customer's province (customers.index): the buyer's province on a sales tax invoice. --}}
<x-ui.field label="Province" name="province" for="province" help="For their sales tax invoices">
    <div wire:key="sel-province-{{ $province }}">
        <x-ui.select wire:model="province" id="province">
            <option value="">Not set</option>
            @foreach (App\Enums\Province::cases() as $p)
                <option value="{{ $p->value }}">{{ $p->label() }}</option>
            @endforeach
        </x-ui.select>
    </div>
</x-ui.field>
