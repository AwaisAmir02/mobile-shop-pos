{{-- CSSD: the instrument sets, each with its tag code. --}}
@if ($sets->isEmpty())
    <x-ui.empty-state title="No sets yet" description="Add each instrument set (its tag code, what is in it, how long a pack stays sterile)." />
@else
    <x-ui.table :headers="['Set', 'Contents', 'Sterile for', '']" stack data-sets>
        @foreach ($sets as $s)
            <x-ui.table-row wire:key="ss-{{ $s->id }}">
                <x-ui.table-cell label="Set" primary>
                    <span class="font-semibold">{{ $s->code }}</span> {{ $s->name }}
                    @unless ($s->is_active)
                        <x-ui.badge variant="neutral">Not in use</x-ui.badge>
                    @endunless
                </x-ui.table-cell>
                <x-ui.table-cell label="Contents"><span class="text-sm text-ink-muted">{{ $s->contents ?: '-' }}</span></x-ui.table-cell>
                <x-ui.table-cell label="Sterile for">{{ $s->shelf_days }} days</x-ui.table-cell>
                <x-ui.table-cell label="" actions>
                    <x-ui.button size="sm" variant="secondary" wire:click="openSet({{ $s->id }})">Edit</x-ui.button>
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
