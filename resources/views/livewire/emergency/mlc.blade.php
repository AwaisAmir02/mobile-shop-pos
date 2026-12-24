<?php

use App\Enums\MlcCaseType;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The medico-legal (MLC) register, a month at a time: each case with the
 * police station, whether and when the police were told, the officer and the
 * docket number. Cases are raised from an ER arrival or an admission; here
 * they are filled in and corrected (a change to what was written keeps the
 * earlier value). Clinical staff only; a doctor limited to their own patients
 * sees theirs.
 */
new #[Layout('layouts.app')] #[Title('MLC register')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $month = '';

    #[Url]
    public string $type = '';

    public function mount(): void
    {
        $this->month = preg_match('/^\d{4}-\d{2}$/', $this->month) ? $this->month : now(DoseSchedule::TIMEZONE)->format('Y-m');
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    #[On('register-saved')]
    public function saved(): void {}

    public function with(): array
    {
        $user = Auth::user();
        $from = Carbon::parse($this->month.'-01', DoseSchedule::TIMEZONE)->startOfMonth()->utc();

        return [
            'cases' => MedicoLegalCase::query()->with('patient:id,name,mr_no', 'employee:id,name', 'arrival:id,er_no', 'admission:id,admission_no')
                ->whereBetween('reported_at', [$from, $from->copy()->addMonth()->subSecond()])
                ->when(MlcCaseType::tryFrom($this->type), fn ($q, $t) => $q->where('case_type', $t->value))
                ->when(PatientScope::isLimited($user), fn ($q) => $q->whereIn('patient_id', PatientScope::apply(Patient::query()->select('patients.id'), $user)))
                ->orderByDesc('reported_at')->paginate(25),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Cases the police must know of: injuries, poisoning, assault.">MLC register</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="emergency" />

    <div class="mb-4 flex flex-wrap gap-3">
        <div class="w-44"><x-ui.input type="month" wire:model.live="month" aria-label="Month" /></div>
        <x-ui.select wire:model.live="type" aria-label="Kind of case" class="w-52">
            <option value="">Every kind</option>
            @foreach (MlcCaseType::cases() as $t)
                <option value="{{ $t->value }}">{{ $t->label() }}</option>
            @endforeach
        </x-ui.select>
    </div>

    @if ($cases->isEmpty())
        <x-ui.empty-state title="No cases this month" description="Raise an MLC from the patient's ER arrival or their admission chart." />
    @else
        <x-ui.table :headers="['MLC no.', 'Patient', 'Case', 'Police', 'Came in', '']" stack data-mlc-register>
            @foreach ($cases as $c)
                <x-ui.table-row wire:key="mlc-{{ $c->id }}">
                    <x-ui.table-cell label="MLC no." primary>
                        <span class="font-semibold">{{ $c->mlc_no }}</span>
                        <span class="block text-xs text-ink-faint">{{ $c->reported_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Patient">{{ $c->patient?->name }} <span class="block text-xs text-ink-faint">{{ $c->patient?->mr_no }}</span></x-ui.table-cell>
                    <x-ui.table-cell label="Case">
                        {{ $c->case_type->label() }}
                        <span class="block text-xs text-ink-faint">{{ $c->employee ? 'Dr '.$c->employee->name : 'No medical officer yet' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Police">
                        {{ $c->police_station ?? '—' }}
                        <span class="block text-xs text-ink-faint">
                            @if ($c->police_informed_at)
                                Told {{ $c->police_informed_at->timezone('Asia/Karachi')->format('d M g:i A') }}
                            @else
                                <span class="text-warning">Not yet told</span>
                            @endif
                            {{ $c->officer_name ? '· '.trim($c->officer_rank.' '.$c->officer_name) : '' }}{{ $c->docket_no ? ' · docket '.$c->docket_no : '' }}
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Came in">
                        @if ($c->arrival)
                            <a href="{{ route('emergency.index') }}" class="text-link hover:underline" wire:navigate>{{ $c->arrival->er_no }}</a>
                        @endif
                        @if ($c->admission)
                            <a href="{{ route('admissions.show', $c->admission_id) }}" class="text-link hover:underline" wire:navigate>{{ $c->admission->admission_no }}</a>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        <x-ui.button size="sm" variant="secondary" x-on:click="$dispatch('open-mlc-form', { caseId: {{ $c->id }} })" data-edit-mlc>Open</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" href="{{ route('health.print', ['kind' => 'mlc', 'id' => $c->id]) }}" target="_blank" data-print-mlc>Print</x-ui.button>
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $cases->links() }}</div>
    @endif

    <livewire:registers.mlc-form />
</div>
