<?php

use App\Actions\Patients;
use App\Enums\AccessAction;
use App\Enums\AdmissionStatus;
use App\Enums\Gender;
use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Customer;
use App\Models\Patient;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\PatientAccess;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * One patient, as the front desk sees them: details, the pinned allergies
 * and conditions, who pays, their visits and admissions with whether each
 * is billed, and where their online-link codes go. Opening it is logged.
 * The records themselves are a separate, clinical screen.
 */
new #[Layout('layouts.app')] #[Title('Patient')] class extends Component
{
    use Toasts, WithFileUploads;

    #[Locked]
    public int $patientId;

    public string $name = '';
    public string $gender = '';
    public string $dateOfBirth = '';
    public string $phone = '';
    public string $cnic = '';
    public string $allergies = '';
    public string $conditions = '';
    public string $relation = '';
    public $photo = null;

    public string $payerSearch = '';

    public function mount(Patient $patient): void
    {
        $this->patientId = $patient->id;
        AuditTrail::record($patient, AccessAction::Viewed, 'Patient details');
    }

    public function openEdit(): void
    {
        $p = $this->patient();
        $this->name = $p->name;
        $this->gender = $p->gender?->value ?? '';
        $this->dateOfBirth = $p->date_of_birth?->toDateString() ?? '';
        $this->phone = $p->phone ? '0'.substr($p->phone, 2) : '';
        $this->cnic = (string) $p->cnic;
        $this->allergies = (string) $p->allergies;
        $this->conditions = (string) $p->conditions;
        $this->relation = (string) $p->relation;
        $this->photo = null;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'patient-edit');
    }

    public function save(): void
    {
        try {
            Patients::update($this->patient(), [
                'name' => $this->name, 'gender' => $this->gender ?: null, 'date_of_birth' => $this->dateOfBirth ?: null, 'phone' => $this->phone ?: null,
                'cnic' => $this->cnic ?: null, 'allergies' => $this->allergies, 'conditions' => $this->conditions, 'relation' => $this->relation ?: null, 'photo' => $this->photo,
            ]);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [['date_of_birth' => 'dateOfBirth'][$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'patient-edit');
        $this->toastSuccess('Saved.');
    }

    public function movePayer(int $customerId): void
    {
        Patients::changePayer($this->patient(), ['customer_id' => Customer::findOrFail($customerId)->id], $this->relation ?: $this->patient()->relation);
        $this->payerSearch = '';
        $this->dispatch('close-modal', name: 'patient-payer');
        $this->toastSuccess('Future bills go on the new account.');
    }

    protected function patient(): Patient
    {
        return Patient::with('payer')->findOrFail($this->patientId);
    }

    public function with(): array
    {
        $user = Auth::user();
        $patient = $this->patient();

        return [
            'patient' => $patient,
            'visits' => Visit::query()->with('employee:id,name')->where('patient_id', $patient->id)->latest('visited_at')->limit(30)
                ->get(['id', 'patient_id', 'employee_id', 'visited_at', 'sale_id', 'status']),
            'admissions' => $user->shop->usesTool(HealthTool::Admissions)
                ? Admission::query()->where('patient_id', $patient->id)->latest('admitted_at')->limit(10)->get(['id', 'patient_id', 'admission_no', 'admitted_at', 'discharged_at', 'status'])
                : collect(),
            'openAdmission' => Admission::query()->where('patient_id', $patient->id)->where('status', AdmissionStatus::Admitted->value)->first(['id', 'admission_no']),
            'canClinical' => $user->hasAccessTo(ShopScreen::HealthClinical) && $user->shop->usesTool(HealthTool::Consultations),
            'canPayer' => $user->hasAccessTo('customers'),
            'codesTo' => PatientAccess::maskedPhone($patient),
            'linkOn' => $user->shop->usesTool(HealthTool::ResultsLink),
            'payerMatches' => mb_strlen($this->payerSearch) >= 2
                ? Customer::query()->where(fn ($q) => $q->where('name', 'like', '%'.$this->payerSearch.'%')->orWhere('phone', 'like', '%'.$this->payerSearch.'%'))->orderBy('name')->limit(8)->get()
                : collect(),
            'relations' => Patient::RELATIONS,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$patient->mr_no.($patient->ageSexLabel() ? ' · '.$patient->ageSexLabel() : '')">
            {{ $patient->name }}
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('patients.index') }}" wire:navigate>All patients</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if ($patient->allergies || $patient->conditions)
        <x-ui.alert variant="warning" class="mb-4" data-pinned>
            @if ($patient->allergies)<p><strong>Allergies:</strong> {{ $patient->allergies }}</p>@endif
            @if ($patient->conditions)<p><strong>Conditions:</strong> {{ $patient->conditions }}</p>@endif
        </x-ui.alert>
    @endif

    <div class="mb-4 flex flex-wrap gap-2" data-page-actions>
        <x-ui.button href="{{ route('opd.index', ['patient' => $patient->id]) }}" wire:navigate>Book OPD</x-ui.button>
        @if ($openAdmission)
            <x-ui.button variant="secondary" href="{{ route('admissions.show', $openAdmission->id) }}" wire:navigate>Admitted · {{ $openAdmission->admission_no }}</x-ui.button>
        @elseif (auth()->user()->shop->usesTool(HealthTool::Admissions))
            <x-ui.button variant="secondary" href="{{ route('wards.index', ['patient' => $patient->id]) }}" wire:navigate>Admit</x-ui.button>
        @endif
        @if ($canClinical)
            <x-ui.button variant="secondary" href="{{ route('patients.records', $patient) }}" wire:navigate data-records>Clinical records</x-ui.button>
        @endif
        <x-ui.button variant="ghost" wire:click="openEdit">Edit details</x-ui.button>
        @if (auth()->user()->is_owner)
            <x-ui.button variant="ghost" href="{{ route('patients.access-log', $patient) }}" wire:navigate data-access-log>Access log</x-ui.button>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card class="p-5 lg:col-span-1">
            <div class="flex items-start gap-4">
                @if ($patient->photo_path)
                    <img src="{{ route('patients.photo', $patient) }}" alt="" class="h-20 w-20 rounded-xl border border-line object-cover">
                @endif
                <dl class="space-y-2 text-sm">
                    <div><dt class="text-xs text-ink-faint">Own mobile</dt><dd>{{ $patient->phone ? PhoneNumber::display($patient->phone) : '—' }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">Date of birth</dt><dd>{{ $patient->date_of_birth ? ($patient->dob_estimated ? 'About '.$patient->date_of_birth->format('Y') : $patient->date_of_birth->format('d M Y')) : '—' }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">CNIC</dt><dd>{{ $patient->cnic ?: '—' }}</dd></div>
                </dl>
            </div>
            <div class="mt-4 border-t border-line pt-4 text-sm">
                <p class="text-xs text-ink-faint">Bills go on</p>
                <p class="font-semibold">
                    @if ($canPayer)
                        <a href="{{ route('customers.show', $patient->customer_id) }}" class="text-link hover:underline" wire:navigate>{{ $patient->payer?->name }}</a>
                    @else
                        {{ $patient->payer?->name }}
                    @endif
                    <span class="font-normal text-ink-faint">· {{ $patient->relation === \App\Models\Patient::SELF ? 'themselves' : ($patient->relation ?: 'payer') }}</span>
                </p>
                <button type="button" class="mt-1 text-sm text-link hover:underline" x-on:click="$dispatch('open-modal', { name: 'patient-payer' })">Change who pays</button>
            </div>
            @if ($linkOn)
                <p class="mt-4 border-t border-line pt-4 text-xs text-ink-muted" data-codes-to>
                    {{ $codesTo ? 'Codes to open records online go to '.$codesTo.'.' : 'No phone of their own for online records yet. Add the patient\'s mobile (a parent\'s, for a child, on the payer account).' }}
                </p>
            @endif
        </x-ui.card>

        <div class="space-y-4 lg:col-span-2">
            <x-ui.card class="p-5">
                <h3 class="mb-3 text-sm font-semibold text-ink">Visits</h3>
                @forelse ($visits as $visit)
                    <div class="flex items-center justify-between border-b border-line py-2 text-sm last:border-0" wire:key="v-{{ $visit->id }}">
                        <span>{{ $visit->visited_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} · {{ $visit->employee?->name ?? 'No doctor' }}</span>
                        <span class="flex items-center gap-2">
                            @if ($visit->sale_id)
                                <a href="{{ route('sales.show', $visit->sale_id) }}" class="text-link hover:underline" wire:navigate>Bill</a>
                            @else
                                <x-ui.badge variant="warning">Not billed</x-ui.badge>
                            @endif
                            @if ($canClinical)
                                <a href="{{ route('visits.show', $visit) }}" class="text-link hover:underline" wire:navigate>Record</a>
                            @endif
                        </span>
                    </div>
                @empty
                    <p class="text-sm text-ink-faint">No visits yet.</p>
                @endforelse
            </x-ui.card>

            @if ($admissions->isNotEmpty())
                <x-ui.card class="p-5">
                    <h3 class="mb-3 text-sm font-semibold text-ink">Admissions</h3>
                    @foreach ($admissions as $admission)
                        <a href="{{ route('admissions.show', $admission->id) }}" class="flex justify-between border-b border-line py-2 text-sm last:border-0 hover:text-link" wire:navigate wire:key="a-{{ $admission->id }}">
                            <span>{{ $admission->admission_no }} · {{ $admission->admitted_at->timezone('Asia/Karachi')->format('d M Y') }}{{ $admission->discharged_at ? ' to '.$admission->discharged_at->timezone('Asia/Karachi')->format('d M Y') : '' }}</span>
                            <span class="text-ink-faint">{{ $admission->status->label() }}</span>
                        </a>
                    @endforeach
                </x-ui.card>
            @endif
        </div>
    </div>

    <x-ui.modal name="patient-edit" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Edit {{ $patient->name }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field label="Name" name="name" for="editName" class="sm:col-span-2"><x-ui.input wire:model="name" id="editName" required /></x-ui.field>
                <x-ui.field label="Sex" name="gender" for="editGender">
                    <x-ui.select wire:model="gender" id="editGender">
                        <option value="">—</option>
                        @foreach (Gender::cases() as $g)
                            <option value="{{ $g->value }}">{{ $g->personLabel() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Date of birth" name="dateOfBirth" for="editDob"><x-ui.input type="date" wire:model="dateOfBirth" id="editDob" /></x-ui.field>
                <x-ui.field label="Patient's own mobile" name="phone" for="editPhone"><x-ui.input wire:model="phone" id="editPhone" inputmode="tel" /></x-ui.field>
                <x-ui.field label="CNIC" name="cnic" for="editCnic"><x-ui.input wire:model="cnic" id="editCnic" /></x-ui.field>
                <x-ui.field label="Allergies" name="allergies" for="editAllergies" class="sm:col-span-2"><x-ui.input wire:model="allergies" id="editAllergies" /></x-ui.field>
                <x-ui.field label="Long-term conditions" name="conditions" for="editConditions" class="sm:col-span-2"><x-ui.input wire:model="conditions" id="editConditions" /></x-ui.field>
                <x-ui.field label="Relation to the payer" name="relation" for="editRelation">
                    <x-ui.select wire:model="relation" id="editRelation">
                        @foreach ($relations as $r)
                            <option value="{{ $r }}">{{ $r }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="New photo" name="photo" for="editPhoto"><x-ui.file-input wire:model="photo" id="editPhoto" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" type="button" x-on:click="$dispatch('close-modal', { name: 'patient-edit' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="patient-payer">
        <div class="space-y-3 p-6">
            <h2 class="text-lg font-bold text-ink">Who pays from now on</h2>
            <p class="text-sm text-ink-muted">Bills already made stay on {{ $patient->payer?->name }}'s account.</p>
            <x-ui.field label="Find the account" name="payerSearch" for="movePayerSearch"><x-ui.input wire:model.live.debounce.300ms="payerSearch" id="movePayerSearch" placeholder="Name or phone" /></x-ui.field>
            @foreach ($payerMatches as $match)
                <button type="button" wire:click="movePayer({{ $match->id }})" class="block w-full rounded-lg px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $match->name }} <span class="text-ink-faint">{{ $match->phone }}</span></button>
            @endforeach
        </div>
    </x-ui.modal>
</div>
