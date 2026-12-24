{{-- Patients in the ER now, most urgent first (emergency.index). Clinical actions need the clinical permission and, for a limited doctor, their own patient. --}}
@if ($waiting->isEmpty())
    <x-ui.empty-state title="No one is waiting in the ER" description="Log each arrival as they come in." />
@else
    <div class="grid gap-3 lg:grid-cols-2" data-er-waiting>
        @foreach ($waiting as $a)
            @php($allowed = $clinical && ($mine === null || in_array($a->patient_id, $mine, true)))
            <x-ui.card @class(['p-4', 'border-danger' => $a->isOverdue()]) wire:key="er-{{ $a->id }}" data-er-arrival="{{ $a->id }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-ink">{{ $a->patient?->name }} <span class="text-xs font-normal text-ink-faint">{{ $a->patient?->ageSexLabel() }}</span></p>
                        <p class="text-xs text-ink-faint">{{ $a->er_no }} · {{ $a->patient?->mr_no }} · {{ $a->arrival_mode->label() }}{{ $a->brought_by ? ' · '.$a->brought_by : '' }}</p>
                        <p class="text-xs text-ink-muted">Arrived {{ $a->arrived_at->timezone('Asia/Karachi')->format('g:i A') }} ({{ $a->arrived_at->diffForHumans(null, true) }} ago)
                            · {{ $a->employee ? 'Dr '.$a->employee->name : 'No doctor yet' }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1">
                        @if ($a->triage)
                            <x-ui.badge :variant="$a->triage->badge()" data-triage="{{ $a->triage->value }}">{{ $a->triage->label() }}</x-ui.badge>
                        @else
                            <x-ui.badge variant="neutral">Not triaged</x-ui.badge>
                        @endif
                        @if ($a->isOverdue())
                            <x-ui.badge variant="danger">Waiting too long</x-ui.badge>
                        @endif
                        @if ($mlcs->has($a->id))
                            <x-ui.badge variant="danger">MLC</x-ui.badge>
                        @endif
                    </div>
                </div>
                @if ($allowed && filled($a->complaint))
                    <p class="mt-2 text-sm">{{ $a->complaint }}</p>
                @endif
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    @if ($allowed)
                        <x-ui.select wire:change="setTriage({{ $a->id }}, $event.target.value)" aria-label="Triage" class="w-44" data-set-triage>
                            <option value="" disabled @selected(! $a->triage)>Set triage</option>
                            @foreach (App\Enums\TriagePriority::cases() as $p)
                                <option value="{{ $p->value }}" @selected($a->triage === $p)>{{ $p->label() }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.button size="sm" variant="secondary" wire:click="openAction({{ $a->id }}, 'er-complaint')">Complaint</x-ui.button>
                    @endif
                    @if ($clinical)
                        <x-ui.button size="sm" variant="secondary" wire:click="openAction({{ $a->id }}, 'er-take')" data-take>{{ $a->employee ? 'Change doctor' : 'Take patient' }}</x-ui.button>
                    @endif
                    @if ($admitOn)
                        <x-ui.button size="sm" variant="secondary" href="{{ route('wards.index', ['patient' => $a->patient_id]) }}" wire:navigate data-admit>Admit</x-ui.button>
                    @endif
                    @if ($allowed)
                        @if (! $mlcs->has($a->id))
                            <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-mlc-form', { patientId: {{ $a->patient_id }}, arrivalId: {{ $a->id }} })" data-er-mlc>MLC</x-ui.button>
                        @endif
                        <x-ui.button size="sm" variant="ghost" wire:click="openAction({{ $a->id }}, 'er-close')" data-er-close>Close</x-ui.button>
                    @endif
                    @include('livewire.emergency.partials.visit-actions')
                </div>
            </x-ui.card>
        @endforeach
    </div>
@endif
