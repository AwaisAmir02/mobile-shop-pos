<?php

use App\Actions\MedicoLegalCases;
use App\Enums\AccessAction;
use App\Enums\Gender;
use App\Enums\HealthTool;
use App\Models\Admission;
use App\Models\BedStay;
use App\Models\BirthRecord;
use App\Models\DeathRecord;
use App\Support\AuditTrail;
use App\Support\ChartAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * An admission's chart, for the ward: the doctor's medicine orders and the
 * doses given (MAR), the vitals through the stay (hourly with the ICU
 * readings in an ICU ward), and the dated notes. Clinical staff only, and a
 * doctor limited to their own patients only for theirs. Opening it is logged
 * once; the parts below check access again on every action. The registers a
 * stay can add to (a birth, a death, an MLC) and a request for blood start
 * from here too.
 */
new #[Layout('layouts.app')] #[Title('Chart')] class extends Component
{
    public const TABS = ['medicines' => 'Medicines', 'vitals' => 'Vitals', 'notes' => 'Notes'];

    #[Locked]
    public int $admissionId;

    #[Url]
    public string $tab = 'medicines';

    public function mount(Admission $admission): void
    {
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);
        $this->admissionId = $admission->id;
        $this->tab = array_key_exists($this->tab, self::TABS) ? $this->tab : 'medicines';
        AuditTrail::record($admission, AccessAction::Viewed, 'Chart');
    }

    /** A register line was added from this screen: show its badge. */
    #[On('register-saved')]
    public function refreshRegisters(): void {}

    public function with(): array
    {
        $admission = Admission::with('patient', 'employee:id,name')->findOrFail($this->admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);
        $shop = Auth::user()->shop;
        $stay = BedStay::query()->with('bed.room.ward')->where('admission_id', $admission->id)->latest('from_at')->first();
        $registers = $shop->usesTool(HealthTool::BirthsDeaths);
        $mlcOn = $shop->usesTool(HealthTool::Emergency);

        return [
            'admission' => $admission,
            'patient' => $admission->patient,
            'bed' => $stay?->bed,
            'icu' => (bool) $stay?->bed?->room?->ward?->is_icu,
            'registers' => $registers,
            'mlcOn' => $mlcOn,
            'bloodOn' => $shop->usesTool(HealthTool::BloodBank),
            'mlc' => $mlcOn ? MedicoLegalCases::for($admission) : null,
            'death' => $registers ? DeathRecord::query()->where('patient_id', $admission->patient_id)->first(['id', 'record_no', 'died_at']) : null,
            'births' => $registers ? BirthRecord::query()->where('admission_id', $admission->id)->orderBy('born_at')->get(['id', 'record_no', 'born_at']) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$admission->admission_no.' · '.$patient->mr_no.' · '.($bed?->fullLabel() ?? 'No bed').($admission->employee ? ' · '.$admission->employee->name : '')">
            {{ $patient->name }}
            @if ($icu)
                <x-ui.badge variant="danger">ICU</x-ui.badge>
            @endif
            @if (! $admission->isOpen())
                <x-ui.badge>{{ $admission->status->label() }}</x-ui.badge>
            @endif
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('admissions.show', $admission) }}" wire:navigate>Admission</x-ui.button>
                <x-ui.button variant="secondary" href="{{ route('nursing.index') }}" wire:navigate>Nursing station</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if (filled($patient->allergies))
        {{-- Read before any medicine is given or ordered. --}}
        <x-ui.alert variant="warning" title="Allergies" class="mb-4" data-allergies>{{ $patient->allergies }}</x-ui.alert>
    @endif

    <div class="mb-4 flex flex-wrap items-center gap-2" data-chart-registers>
        @if ($mlc)
            <a href="{{ route('emergency.mlc') }}" wire:navigate><x-ui.badge variant="danger">MLC {{ $mlc->mlc_no }}</x-ui.badge></a>
        @endif
        @foreach ($births as $birth)
            <a href="{{ route('health.print', ['kind' => 'birth', 'id' => $birth->id]) }}" target="_blank"><x-ui.badge variant="success">Birth {{ $birth->record_no }}</x-ui.badge></a>
        @endforeach
        @if ($death)
            <a href="{{ route('health.print', ['kind' => 'death', 'id' => $death->id]) }}" target="_blank"><x-ui.badge variant="neutral">Death {{ $death->record_no }}</x-ui.badge></a>
        @endif

        @if ($admission->isOpen())
            @if ($bloodOn)
                <x-ui.button size="sm" variant="ghost" href="{{ route('blood-bank.requests', ['patient' => $patient->id]) }}" wire:navigate data-request-blood>
                    Request blood
                </x-ui.button>
            @endif
            @if ($mlcOn && ! $mlc)
                <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-mlc-form', { patientId: {{ $patient->id }}, admissionId: {{ $admission->id }} })" data-raise-mlc>
                    Raise MLC
                </x-ui.button>
            @endif
            @if ($registers && $patient->gender !== Gender::Male)
                <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-birth-form', { admissionId: {{ $admission->id }} })" data-record-birth>Record a birth</x-ui.button>
            @endif
            @if ($registers && ! $death)
                <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-death-form', { patientId: {{ $patient->id }}, admissionId: {{ $admission->id }} })" data-record-death>
                    Record the death
                </x-ui.button>
            @endif
        @endif
    </div>

    <nav class="mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="Chart">
        @foreach ($this::TABS as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" data-chart-tab="{{ $key }}" @if ($tab === $key) aria-current="page" @endif
                @class([
                    'relative shrink-0 whitespace-nowrap px-3.5 pb-3 pt-2 text-sm font-semibold transition-colors',
                    'text-on-primary-soft after:absolute after:inset-x-2 after:-bottom-px after:h-0.5 after:rounded-full after:bg-primary' => $tab === $key,
                    'text-ink-faint hover:text-ink' => $tab !== $key,
                ])>{{ $label }}</button>
        @endforeach
    </nav>

    @if ($tab === 'medicines')
        <livewire:admissions.chart.medicines :admission-id="$admission->id" :key="'med-'.$admission->id" />
    @elseif ($tab === 'vitals')
        <livewire:admissions.chart.vitals :admission-id="$admission->id" :icu="$icu" :key="'vit-'.$admission->id" />
    @else
        <livewire:admissions.chart.notes :admission-id="$admission->id" :key="'note-'.$admission->id" />
    @endif

    @if ($mlcOn)
        <livewire:registers.mlc-form />
    @endif
    @if ($registers)
        <livewire:registers.birth-form />
        <livewire:registers.death-form />
    @endif
</div>
