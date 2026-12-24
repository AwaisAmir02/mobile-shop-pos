{{-- CSSD: packs at a ward, a theatre or elsewhere, oldest first. --}}
@if ($out->isEmpty())
    <x-ui.empty-state title="Nothing out" description="Packs sent to a ward or theatre show here until they come back." />
@else
    <x-ui.table :headers="['Set', 'Sent to', 'Sent', '']" stack data-out>
        @foreach ($out as $p)
            <x-ui.table-row wire:key="po-{{ $p->id }}">
                <x-ui.table-cell label="Set" primary>
                    <span class="font-semibold">{{ $p->set?->code }}</span> <span class="text-ink-muted">{{ $p->set?->name }}</span>
                    <span class="block text-xs text-ink-faint">{{ $p->cycle?->cycle_no }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="Sent to">{{ $p->destination() }}</x-ui.table-cell>
                <x-ui.table-cell label="Sent">
                    {{ $p->issued_at->timezone(App\Support\DoseSchedule::TIMEZONE)->format('d M g:i A') }}
                    <span class="block text-xs text-ink-faint">by {{ $p->issuer?->name }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="" actions>
                    <x-ui.button size="sm" variant="secondary" wire:click="returned({{ $p->id }})" data-pack-back>Came back</x-ui.button>
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
