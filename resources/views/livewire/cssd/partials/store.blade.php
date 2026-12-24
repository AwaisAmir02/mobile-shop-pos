{{-- CSSD: sterile packs ready to go out (the latest load of each set, passed). --}}
@if ($shelf->isEmpty())
    <x-ui.empty-state title="Nothing on the shelf" description="Record a load and check it; its packs show here until they go out." />
@else
    <x-ui.table :headers="['Set', 'Load', 'Sterile until', '']" stack data-shelf>
        @foreach ($shelf as $p)
            <x-ui.table-row wire:key="sp-{{ $p->id }}">
                <x-ui.table-cell label="Set" primary>
                    <span class="font-semibold">{{ $p->set?->code }}</span> <span class="text-ink-muted">{{ $p->set?->name }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="Load">
                    {{ $p->cycle?->cycle_no }}
                    <span class="block text-xs text-ink-faint">{{ $p->cycle?->method->label() }} · {{ $p->cycle?->run_at->timezone(App\Support\DoseSchedule::TIMEZONE)->format('d M g:i A') }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="Sterile until">
                    @if ($p->sterile_until->lt($today))
                        <x-ui.badge variant="danger" data-pack-expired>Past {{ $p->sterile_until->format('d M Y') }}</x-ui.badge>
                        <span class="block text-xs text-ink-faint">Process it again.</span>
                    @else
                        {{ $p->sterile_until->format('d M Y') }}
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="" actions>
                    @unless ($p->sterile_until->lt($today))
                        <x-ui.button size="sm" wire:click="openIssue({{ $p->id }})" data-send-pack>Send</x-ui.button>
                    @endunless
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
