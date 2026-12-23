<?php

use App\Actions\Admissions;
use App\Actions\HospitalSetup;
use App\Actions\Patients;
use App\Enums\BedStatus;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Bed;
use App\Models\BedStay;
use App\Models\Department;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Ward;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * The bed board: every ward's rooms and beds, who is in each, and which are
 * being cleaned or out of service. Admit a patient to a free bed, with the
 * attending doctor and an advance. Wards, rooms and rates are set up in
 * Health Setup.
 */
new #[Layout('layouts.app')] #[Title('Beds')] class extends Component
{
    use PicksPaymentMethod, Toasts;

    public string $patientSearch = '';
    public ?int $patientId = null;
    public string $bedId = '';
    public string $doctorId = '';
    public string $departmentId = '';
    public string $reason = '';
    public string $icdCode = '';
    public string $advance = '';

    public function mount(): void
    {
        if ($patient = request()->integer('patient')) {
            $this->openAdmit(null, Patient::findOrFail($patient)->id);
        }
    }

    public function openAdmit(?int $bedId = null, ?int $patientId = null): void
    {
        $this->reset(['patientSearch', 'doctorId', 'departmentId', 'reason', 'icdCode', 'advance']);
        $this->patientId = $patientId;
        $this->bedId = $bedId ? (string) $bedId : '';
        $this->paymentMethod = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'admit');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function admit(): void
    {
        $this->validate(['patientId' => ['required'], 'bedId' => ['required'], 'advance' => ['nullable', 'numeric', 'min:0']], ['patientId.required' => 'Choose the patient.', 'bedId.required' => 'Choose a free bed.']);
        [$method, $account] = $this->chosenPaymentMethod();

        try {
            $admission = Admissions::admit(Patient::findOrFail($this->patientId), (int) $this->bedId, $this->doctorId !== '' ? (int) $this->doctorId : null,
                $this->departmentId !== '' ? (int) $this->departmentId : null, $this->reason, $this->icdCode, (float) $this->advance, $method, $account, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'admit');
        $this->toastSuccess('Admitted, '.$admission->admission_no.'.');
        $this->redirectRoute('admissions.show', $admission->id, navigate: true);
    }

    public function setStatus(int $bedId, string $status): void
    {
        try {
            HospitalSetup::setBedStatus(Bed::findOrFail($bedId), BedStatus::from($status));
            $this->toastSuccess('Bed updated.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $wards = Ward::query()->with(['rooms' => fn ($q) => $q->orderBy('name'), 'rooms.beds' => fn ($q) => $q->orderBy('label')])->orderBy('sort_order')->orderBy('name')->get();
        $stays = BedStay::query()->with('admission:id,admission_no,patient_id', 'admission.patient:id,name,mr_no')->whereNull('to_at')->get()->keyBy('bed_id');
        // Each bed knows its room and ward without a query per bed (Bed::fullLabel).
        $beds = $wards->flatMap(fn ($w) => $w->rooms->flatMap(fn ($r) => $r->setRelation('ward', $w)->beds->each(fn ($b) => $b->setRelation('room', $r))));

        return [
            'wards' => $wards,
            'stays' => $stays,
            'freeBeds' => $beds->filter(fn ($b) => $b->status === BedStatus::Free && ! $stays->has($b->id)),
            'counts' => ['beds' => $beds->count(), 'occupied' => $stays->count(), 'free' => $beds->filter(fn ($b) => $b->status === BedStatus::Free && ! $stays->has($b->id))->count()],
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'chosenPatient' => $this->patientId ? Patient::find($this->patientId) : null,
            'patientMatches' => mb_strlen($this->patientSearch) >= 2 ? Patients::search(Auth::user()->shop_id, $this->patientSearch)->orderBy('name')->limit(8)->get() : collect(),
            'paymentAccounts' => $this->paymentAccounts(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$counts['occupied'].' of '.$counts['beds'].' beds occupied · '.$counts['free'].' free'">Beds</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex justify-end"><x-ui.button wire:click="openAdmit" data-admit>Admit patient</x-ui.button></div>

    @if ($wards->isEmpty())
        <x-ui.empty-state title="No wards yet" description="Add your wards, rooms and beds in Health Setup." />
    @endif

    <div class="space-y-4" data-bed-board>
        @foreach ($wards as $ward)
            <x-ui.card class="p-4" wire:key="w-{{ $ward->id }}">
                <h3 class="mb-3 font-semibold text-ink">{{ $ward->name }}</h3>
                @foreach ($ward->rooms as $room)
                    <p class="mb-1 text-xs text-ink-faint">{{ $room->name }} · Rs {{ number_format((float) $room->daily_rate) }} a day</p>
                    <div class="mb-3 grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                        @foreach ($room->beds as $bed)
                            @php($stay = $stays->get($bed->id))
                            <div wire:key="b-{{ $bed->id }}" data-bed="{{ $bed->id }}" @class(['rounded-lg border p-2 text-xs',
                                'border-primary bg-primary-soft/40' => $stay,
                                'border-line bg-surface' => ! $stay && $bed->status === BedStatus::Free,
                                'border-warning/40 bg-warning/10' => ! $stay && $bed->status === BedStatus::Cleaning,
                                'border-line bg-surface-sunken text-ink-faint' => ! $stay && $bed->status === BedStatus::OutOfService])>
                                <p class="font-semibold">Bed {{ $bed->label }}</p>
                                @if ($stay)
                                    <a href="{{ route('admissions.show', $stay->admission_id) }}" class="block truncate text-link hover:underline" wire:navigate>{{ $stay->admission?->patient?->name }}</a>
                                    <span class="text-ink-faint">{{ $stay->admission?->admission_no }}</span>
                                @elseif ($bed->status === BedStatus::Free)
                                    <button type="button" class="text-link hover:underline" wire:click="openAdmit({{ $bed->id }})">Admit</button>
                                    · <button type="button" class="text-ink-faint hover:underline" wire:click="setStatus({{ $bed->id }}, 'out_of_service')">Take out of use</button>
                                @else
                                    <span>{{ $bed->status->label() }}</span>
                                    <button type="button" class="block text-link hover:underline" wire:click="setStatus({{ $bed->id }}, 'free')">Mark free</button>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </x-ui.card>
        @endforeach
    </div>

    <x-ui.modal name="admit" max-width="lg">
        <form wire:submit="admit" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Admit a patient</h2>
            @if ($chosenPatient)
                <p class="text-sm">Admitting <strong>{{ $chosenPatient->name }}</strong> · {{ $chosenPatient->mr_no }} <button type="button" class="text-link hover:underline" wire:click="$set('patientId', null)">change</button></p>
            @else
                <x-ui.field label="Patient" name="patientId" for="admitPatient" help="Register new patients on Patients first."><x-ui.input wire:model.live.debounce.300ms="patientSearch" id="admitPatient" /></x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <x-ui.field label="Bed" name="bedId" for="admitBed">
                <x-ui.select wire:model="bedId" id="admitBed">
                    <option value="">Choose a free bed</option>
                    @foreach ($freeBeds as $bed)
                        <option value="{{ $bed->id }}">{{ $bed->fullLabel() }} · Rs {{ number_format((float) $bed->room?->daily_rate) }}/day</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Attending doctor" name="doctorId" for="admitDoctor">
                    <x-ui.select wire:model="doctorId" id="admitDoctor">
                        <option value="">—</option>
                        @foreach ($doctors as $d)
                            <option value="{{ $d->employee_id }}">{{ $d->displayName() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Department" name="departmentId" for="admitDept">
                    <x-ui.select wire:model="departmentId" id="admitDept">
                        <option value="">The doctor's</option>
                        @foreach ($departments as $dep)
                            <option value="{{ $dep->id }}">{{ $dep->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <x-ui.field label="Reason for admission" name="reason" for="admitReason" help="A clinical note: only staff with clinical access see it."><x-ui.input wire:model="reason" id="admitReason" /></x-ui.field>
            <x-ui.field label="ICD-10 code (optional)" name="icdCode" for="admitIcd" class="w-48"><x-ui.input wire:model="icdCode" id="admitIcd" /></x-ui.field>
            <x-ui.field label="Advance deposit" name="advance" for="advance"><x-ui.input type="number" step="0.01" min="0" wire:model="advance" id="advance" /></x-ui.field>
            <x-sales.payment-method-picker :accounts="$paymentAccounts" :value="$paymentMethod" amount="advance" />
            <div class="flex justify-end"><x-ui.button type="submit">Admit</x-ui.button></div>
        </form>
    </x-ui.modal>
    <livewire:shop-accounts.quick-create />
</div>
