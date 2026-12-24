{{-- The day's arrivals that left the ER, with what happened (emergency.index). --}}
@if ($closed->isEmpty())
    <p class="text-sm text-ink-muted">None on this day.</p>
@else
    <x-ui.table :headers="['ER no.', 'Patient', 'Arrived', 'Triage', 'Outcome', '']" stack data-er-closed>
        @foreach ($closed as $a)
            @php($allowed = $clinical && ($mine === null || in_array($a->patient_id, $mine, true)))
            <x-ui.table-row wire:key="erc-{{ $a->id }}">
                <x-ui.table-cell label="ER no.">{{ $a->er_no }}</x-ui.table-cell>
                <x-ui.table-cell label="Patient">{{ $a->patient?->name }} <span class="text-xs text-ink-faint">{{ $a->patient?->mr_no }}</span></x-ui.table-cell>
                <x-ui.table-cell label="Arrived">{{ $a->arrived_at->timezone('Asia/Karachi')->format('g:i A') }}</x-ui.table-cell>
                <x-ui.table-cell label="Triage">
                    @if ($a->triage)
                        <x-ui.badge :variant="$a->triage->badge()">{{ $a->triage->label() }}</x-ui.badge>
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="Outcome">
                    <x-ui.badge :variant="$a->outcome->badge()">{{ $a->outcome->label() }}</x-ui.badge>
                    @if ($a->admission)
                        <a href="{{ route('admissions.show', $a->admission_id) }}" class="text-xs text-link hover:underline" wire:navigate>{{ $a->admission->admission_no }}</a>
                    @endif
                    @if ($a->referred_to)
                        <span class="text-xs text-ink-muted">to {{ $a->referred_to }}</span>
                    @endif
                    <span class="text-xs text-ink-faint">{{ $a->outcome_at?->timezone('Asia/Karachi')->format('g:i A') }}</span>
                </x-ui.table-cell>
                <x-ui.table-cell label="">
                    @include('livewire.emergency.partials.visit-actions')
                    @if ($mlcs->has($a->id))
                        <x-ui.badge variant="danger">MLC</x-ui.badge>
                    @endif
                    @if ($allowed && $deathsOn && $a->outcome->isDeath())
                        @if ($deaths->has($a->patient_id))
                            <x-ui.badge variant="neutral">{{ $deaths->get($a->patient_id) }}</x-ui.badge>
                        @else
                            <x-ui.button size="sm" variant="secondary" x-on:click="$dispatch('open-death-form', { patientId: {{ $a->patient_id }}, arrivalId: {{ $a->id }} })" data-er-death>
                                Record the death
                            </x-ui.button>
                        @endif
                    @endif
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
    <div class="mt-3">{{ $closed->links() }}</div>
@endif
