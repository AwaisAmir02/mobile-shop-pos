{{-- Staff leave: the shop's own leave types. --}}
@if ($types->isEmpty())
    <x-ui.empty-state title="No leave types yet" description="Add the kinds of leave you give, like Annual 14 days, Sick 8 days, Casual 10 days." />
@else
    <x-ui.table :headers="['Leave type', 'Days a year', 'Paid', '']" stack data-leave-types>
        @foreach ($types as $t)
            <x-ui.table-row wire:key="lt-{{ $t->id }}">
                <x-ui.table-cell label="Leave type" primary>
                    <span class="font-semibold">{{ $t->name }}</span>
                    @unless ($t->is_active)
                        <x-ui.badge>Not in use</x-ui.badge>
                    @endunless
                </x-ui.table-cell>
                <x-ui.table-cell label="Days a year">{{ $t->days_per_year !== null ? App\Actions\Leaves::days((float) $t->days_per_year) : 'No limit' }}</x-ui.table-cell>
                <x-ui.table-cell label="Paid">{{ $t->is_paid ? 'Paid' : 'Unpaid' }}</x-ui.table-cell>
                <x-ui.table-cell label="" actions><x-ui.button size="sm" variant="secondary" wire:click="openType({{ $t->id }})">Edit</x-ui.button></x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
