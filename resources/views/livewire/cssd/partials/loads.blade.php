{{-- CSSD: sterilizer loads, unchecked ones first. --}}
@if ($cycles->isEmpty())
    <x-ui.empty-state title="No loads yet" description="Record each sterilizer run with the sets that went in." />
@else
    <x-ui.table :headers="['Load', 'Sets', 'Run by', 'Result', '']" stack data-loads>
        @foreach ($cycles as $c)
            <x-ui.table-row wire:key="cy-{{ $c->id }}">
                <x-ui.table-cell label="Load" primary>
                    <span class="font-semibold">{{ $c->cycle_no }}</span>
                    <span class="block text-xs text-ink-faint">{{ $c->method->label() }}{{ $c->machine ? ' · '.$c->machine : '' }}
                        · {{ $c->run_at->timezone(App\Support\DoseSchedule::TIMEZONE)->format('d M Y g:i A') }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="Sets">{{ $c->packs->pluck('set.code')->join(', ') }}</x-ui.table-cell>
                <x-ui.table-cell label="Run by">
                    {{ $c->user?->name }}
                    @if ($c->checker)
                        <span class="block text-xs text-ink-faint">Checked by {{ $c->checker->name }}</span>
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="Result">
                    <x-ui.badge :variant="$c->result->badge()">{{ $c->result->label() }}</x-ui.badge>
                    @if ($c->note)
                        <span class="block text-xs text-ink-faint">{{ $c->note }}</span>
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="" actions>
                    @if ($c->result === App\Enums\CycleResult::Pending)
                        <x-ui.button size="sm" wire:click="openCheck({{ $c->id }})" data-check-load>Check</x-ui.button>
                    @endif
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
    <div class="mt-3">{{ $cycles->links() }}</div>
@endif
