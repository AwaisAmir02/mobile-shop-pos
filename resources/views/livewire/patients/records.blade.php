<?php

use App\Enums\AccessAction;
use App\Enums\HealthTool;
use App\Models\Admission;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * A patient's clinical history in one place: visits with their diagnoses,
 * prescriptions, tests and admissions, newest first. Clinical permission
 * only; a doctor limited to their own patients sees only theirs. Opening it
 * is logged once.
 */
new #[Layout('layouts.app')] #[Title('Clinical records')] class extends Component
{
    #[Locked]
    public int $patientId;

    public function mount(Patient $patient): void
    {
        abort_unless(PatientScope::allows(Auth::user(), $patient), 404);
        $this->patientId = $patient->id;
        AuditTrail::record($patient, AccessAction::Viewed, 'Clinical records');
    }

    public function with(): array
    {
        $patient = Patient::findOrFail($this->patientId);
        $shop = Auth::user()->shop;

        return [
            'patient' => $patient,
            'visits' => Visit::query()->with('employee:id,name')->where('patient_id', $patient->id)->latest('visited_at')->limit(50)->get(),
            'prescriptions' => PatientPrescription::query()->with('items')->where('patient_id', $patient->id)->whereNotNull('signed_at')->latest('id')->limit(30)->get(),
            'labs' => $shop->usesTool(HealthTool::LabOrders) ? LabOrder::query()->with('results')->where('patient_id', $patient->id)->latest('id')->limit(30)->get() : collect(),
            'admissions' => $shop->usesTool(HealthTool::Admissions) ? Admission::query()->where('patient_id', $patient->id)->latest('admitted_at')->limit(10)->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$patient->mr_no.($patient->ageSexLabel() ? ' · '.$patient->ageSexLabel() : '')">
            {{ $patient->name }}: records
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('patients.show', $patient) }}" wire:navigate>Patient</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if ($patient->allergies || $patient->conditions)
        <x-ui.alert variant="warning" class="mb-4">
            @if ($patient->allergies)<p><strong>Allergies:</strong> {{ $patient->allergies }}</p>@endif
            @if ($patient->conditions)<p><strong>Conditions:</strong> {{ $patient->conditions }}</p>@endif
        </x-ui.alert>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card class="p-5" data-visits>
            <h3 class="mb-3 text-sm font-semibold text-ink">Visits</h3>
            @forelse ($visits as $visit)
                <a href="{{ route('visits.show', $visit) }}" class="block border-b border-line py-2 text-sm last:border-0 hover:text-link" wire:navigate wire:key="v-{{ $visit->id }}">
                    <span class="font-semibold">{{ $visit->visited_at->timezone('Asia/Karachi')->format('d M Y') }}</span> · {{ $visit->employee?->name ?? 'No doctor' }}
                    <span class="block text-ink-muted">{{ $visit->icd_code ? $visit->icd_code.' '.$visit->icd_label : ($visit->diagnosis ? str($visit->diagnosis)->limit(80) : 'No diagnosis written') }}</span>
                    <span class="text-xs text-ink-faint">{{ $visit->isSigned() ? 'Signed' : 'Open' }}{{ $visit->is_private ? ' · kept off the online link' : '' }}</span>
                </a>
            @empty
                <p class="text-sm text-ink-faint">No visits yet.</p>
            @endforelse
        </x-ui.card>

        <div class="space-y-4">
            <x-ui.card class="p-5">
                <h3 class="mb-3 text-sm font-semibold text-ink">Prescriptions</h3>
                @forelse ($prescriptions as $rx)
                    <div class="border-b border-line py-2 text-sm last:border-0" wire:key="rx-{{ $rx->id }}">
                        <div class="flex justify-between"><span class="text-xs text-ink-faint">{{ $rx->signed_at->timezone('Asia/Karachi')->format('d M Y') }}</span>
                            <a href="{{ route('health.print', ['kind' => 'prescription', 'id' => $rx->id]) }}" target="_blank" class="text-xs text-link hover:underline">Print</a></div>
                        <p>{{ $rx->items->pluck('medicine')->join(', ') }}</p>
                    </div>
                @empty
                    <p class="text-sm text-ink-faint">None signed yet.</p>
                @endforelse
            </x-ui.card>

            @if ($labs->isNotEmpty())
                <x-ui.card class="p-5">
                    <h3 class="mb-3 text-sm font-semibold text-ink">Tests</h3>
                    @foreach ($labs as $lab)
                        <a href="{{ route('lab.show', $lab) }}" class="flex justify-between border-b border-line py-2 text-sm last:border-0 hover:text-link" wire:navigate wire:key="l-{{ $lab->id }}">
                            <span>{{ $lab->created_at->timezone('Asia/Karachi')->format('d M Y') }} · {{ $lab->test_name }}</span>
                            <span class="text-ink-faint">{{ $lab->status->label() }}{{ $lab->results->contains(fn ($r) => $r->flag?->isOut()) ? ' · out of range' : '' }}</span>
                        </a>
                    @endforeach
                </x-ui.card>
            @endif

            @if ($admissions->isNotEmpty())
                <x-ui.card class="p-5">
                    <h3 class="mb-3 text-sm font-semibold text-ink">Admissions</h3>
                    @foreach ($admissions as $admission)
                        <a href="{{ route('admissions.show', $admission->id) }}" class="block border-b border-line py-2 text-sm last:border-0 hover:text-link" wire:navigate wire:key="a-{{ $admission->id }}">
                            {{ $admission->admission_no }} · {{ $admission->admitted_at->timezone('Asia/Karachi')->format('d M Y') }}
                            <span class="block text-ink-muted">{{ $admission->final_diagnosis ? str($admission->final_diagnosis)->limit(80) : ($admission->icd_code ? $admission->icd_code.' '.$admission->icd_label : $admission->status->label()) }}</span>
                        </a>
                    @endforeach
                </x-ui.card>
            @endif
        </div>
    </div>
</div>
