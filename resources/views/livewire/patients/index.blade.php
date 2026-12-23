<?php

use App\Actions\Patients;
use App\Enums\Gender;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Patient;
use App\Support\BranchContext;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Patients (Hospitals & Clinics): register a patient with their MR number
 * and the account that pays their bills (themselves, a parent, an
 * employer), and find one by MR number, name, phone or CNIC. What is
 * shown here is the front desk's: no clinical notes.
 */
new #[Layout('layouts.app')] #[Title('Patients')] class extends Component
{
    use Toasts, WithFileUploads;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $name = '';
    public string $gender = '';
    public string $dateOfBirth = '';
    public string $age = '';
    public string $phone = '';
    public string $cnic = '';
    public string $allergies = '';
    public string $conditions = '';
    public $photo = null;

    public string $payerMode = 'self';
    public string $payerName = '';
    public string $payerPhone = '';
    public string $relation = 'Son';
    public string $payerSearch = '';
    public ?int $payerId = null;

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function openCreate(): void
    {
        $this->reset(['name', 'gender', 'dateOfBirth', 'age', 'phone', 'cnic', 'allergies', 'conditions', 'photo', 'payerName', 'payerPhone', 'payerSearch', 'payerId']);
        $this->payerMode = 'self';
        $this->relation = 'Son';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'patient-form');
    }

    public function register(): void
    {
        $fields = [
            'name' => $this->name, 'gender' => $this->gender ?: null, 'date_of_birth' => $this->dateOfBirth ?: null, 'age' => $this->age === '' ? null : $this->age,
            'phone' => $this->phone ?: null, 'cnic' => $this->cnic ?: null, 'allergies' => $this->allergies, 'conditions' => $this->conditions, 'photo' => $this->photo,
            'relation' => $this->payerMode === 'self' ? null : $this->relation,
        ];
        $payer = match ($this->payerMode) {
            'existing' => ['customer_id' => $this->payerId],
            'new' => ['name' => $this->payerName, 'phone' => $this->payerPhone],
            default => [],
        };

        try {
            if ($this->payerMode === 'existing' && ! $this->payerId) {
                throw ValidationException::withMessages(['payerSearch' => 'Choose the account that pays.']);
            }

            $patient = Patients::register(Auth::user()->shop_id, $fields, $payer);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [['date_of_birth' => 'dateOfBirth'][$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'patient-form');
        $this->toastSuccess($patient->name.' registered, '.$patient->mr_no.'.');
        $this->redirectRoute('patients.show', $patient, navigate: true);
    }

    public function choosePayer(int $id): void
    {
        $this->payerId = Customer::findOrFail($id)->id;
        $this->payerSearch = '';
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;
        $phone = PhoneNumber::normalize($this->payerPhone);

        return [
            'patients' => Patients::search($shopId, $this->search)->with('payer:id,name,phone')->withMax('visits', 'visited_at')
                ->orderByDesc('id')->limit(100)->get(),
            'payerMatches' => $this->payerMode === 'existing' && mb_strlen($this->payerSearch) >= 2
                ? Customer::query()->where(fn ($q) => $q->where('name', 'like', '%'.$this->payerSearch.'%')->orWhere('phone', 'like', '%'.$this->payerSearch.'%'))->orderBy('name')->limit(8)->get()
                : collect(),
            'chosenPayer' => $this->payerId ? Customer::find($this->payerId) : null,
            'samePhoneAccount' => $this->payerMode === 'new' && $phone ? Customer::query()->where('phone_normalized', $phone)->orderBy('id')->first() : null,
            'relations' => array_values(array_diff(Patient::RELATIONS, [Patient::SELF])),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Register, find, and see who pays">Patients</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
        <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="MR no., name, phone or CNIC" class="w-80" aria-label="Search patients" />
        <x-ui.button wire:click="openCreate" data-register>Register Patient</x-ui.button>
    </div>

    <x-health.data-notice />

    @if ($patients->isEmpty())
        <x-ui.empty-state title="{{ $search === '' ? 'No patients yet' : 'No patient matches' }}" description="Register a patient to give them an MR number and an account for their bills." />
    @else
        <x-ui.table :headers="['Patient', 'Age / sex', 'Pays', 'Last visit']" data-patients>
            @foreach ($patients as $patient)
                <tr wire:key="patient-{{ $patient->id }}">
                    <td class="px-4 py-2.5 text-sm">
                        <a href="{{ route('patients.show', $patient) }}" class="font-semibold text-ink hover:text-link hover:underline" wire:navigate>{{ $patient->name }}</a>
                        <span class="block text-xs text-ink-faint">{{ $patient->mr_no }}{{ $patient->phone ? ' · '.PhoneNumber::display($patient->phone) : '' }}</span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $patient->ageSexLabel() ?: '—' }}</td>
                    <td class="px-4 py-2.5 text-sm">
                        {{ $patient->relation === Patient::SELF ? 'Self' : $patient->payer?->name }}
                        @if ($patient->relation && $patient->relation !== Patient::SELF)
                            <span class="block text-xs text-ink-faint">{{ $patient->relation }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $patient->visits_max_visited_at ? Carbon::parse($patient->visits_max_visited_at)->timezone('Asia/Karachi')->format('d M Y') : '—' }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="patient-form" max-width="2xl">
        <form wire:submit="register" class="space-y-5 p-6">
            <h2 class="text-lg font-bold text-ink">Register a patient</h2>

            <div class="grid gap-4 sm:grid-cols-2">
                <x-ui.field label="Name" name="name" for="name" class="sm:col-span-2"><x-ui.input wire:model="name" id="name" required /></x-ui.field>
                <x-ui.field label="Sex" name="gender" for="gender">
                    <x-ui.select wire:model="gender" id="gender">
                        <option value="">—</option>
                        @foreach (Gender::cases() as $g)
                            <option value="{{ $g->value }}">{{ $g->personLabel() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <div class="grid grid-cols-2 gap-2">
                    <x-ui.field label="Date of birth" name="dateOfBirth" for="dateOfBirth"><x-ui.input type="date" wire:model="dateOfBirth" id="dateOfBirth" /></x-ui.field>
                    <x-ui.field label="or age" name="age" for="age"><x-ui.input type="number" min="0" max="120" wire:model="age" id="age" /></x-ui.field>
                </div>
                <x-ui.field label="Patient's own mobile" name="phone" for="phone" help="Their codes for the online link go here."><x-ui.input wire:model="phone" id="phone" inputmode="tel" /></x-ui.field>
                <x-ui.field label="CNIC" name="cnic" for="cnic" help="Kept encrypted."><x-ui.input wire:model="cnic" id="cnic" placeholder="35202-1234567-1" /></x-ui.field>
                <x-ui.field label="Allergies" name="allergies" for="allergies" class="sm:col-span-2"><x-ui.input wire:model="allergies" id="allergies" placeholder="Penicillin, none known…" /></x-ui.field>
                <x-ui.field label="Long-term conditions" name="conditions" for="conditions" class="sm:col-span-2"><x-ui.input wire:model="conditions" id="conditions" placeholder="Diabetes, hypertension…" /></x-ui.field>
                <x-ui.field label="Photo (optional)" name="photo" for="photo" class="sm:col-span-2"><x-ui.file-input wire:model="photo" id="photo" accept="image/*" /></x-ui.field>
            </div>

            <fieldset class="space-y-3 rounded-xl border border-line p-4">
                <legend class="px-1 text-sm font-semibold text-ink">Who pays the bills</legend>
                <x-ui.segmented wire:model.live="payerMode" name="payerMode" label="Who pays" :options="['self' => 'The patient', 'existing' => 'An existing account', 'new' => 'Someone else']" />
                @if ($payerMode === 'existing')
                    @if ($chosenPayer)
                        <p class="text-sm">Bills go on <strong>{{ $chosenPayer->name }}</strong>{{ $chosenPayer->phone ? ' · '.$chosenPayer->phone : '' }} <button type="button" class="text-link hover:underline" wire:click="$set('payerId', null)">change</button></p>
                    @else
                        <x-ui.field label="Find the account" name="payerSearch" for="payerSearch"><x-ui.input wire:model.live.debounce.300ms="payerSearch" id="payerSearch" placeholder="Name or phone" /></x-ui.field>
                        @foreach ($payerMatches as $match)
                            <button type="button" wire:click="choosePayer({{ $match->id }})" class="block w-full rounded-lg px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $match->name }} <span class="text-ink-faint">{{ $match->phone }}</span></button>
                        @endforeach
                    @endif
                @elseif ($payerMode === 'new')
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="Payer's name" name="payerName" for="payerName"><x-ui.input wire:model="payerName" id="payerName" /></x-ui.field>
                        <x-ui.field label="Payer's mobile" name="payerPhone" for="payerPhone"><x-ui.input wire:model.live.debounce.400ms="payerPhone" id="payerPhone" inputmode="tel" /></x-ui.field>
                    </div>
                    @if ($samePhoneAccount)
                        <p class="text-sm text-ink-muted">That number is already {{ $samePhoneAccount->name }}'s account: the bills go there.</p>
                    @endif
                @endif
                @if ($payerMode !== 'self')
                    <x-ui.field label="The patient is the payer's" name="relation" for="relation" class="w-56">
                        <x-ui.select wire:model="relation" id="relation">
                            @foreach ($relations as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
            </fieldset>

            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" type="button" x-on:click="$dispatch('close-modal', { name: 'patient-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Register</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
