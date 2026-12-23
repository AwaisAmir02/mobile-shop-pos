<?php

use App\Actions\ClinicalRecords;
use App\Actions\LabOrders;
use App\Actions\Visits;
use App\Enums\AccessAction;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\Icd10;
use App\Support\PatientScope;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * The consultation record: complaint, vitals, examination, diagnosis with
 * its ICD-10 code, advice and follow-up, written while the visit is open and
 * signed when done. After signing nothing is edited: a correction is an
 * amendment with a reason, shown beside the original. Prescriptions
 * (visits.prescription) and tests are ordered from here. Opening it is
 * logged; a doctor limited to their own patients can't open another's.
 */
new #[Layout('layouts.app')] #[Title('Visit')] class extends Component
{
    use Toasts;

    #[Locked]
    public int $visitId;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $icdSearch = '';
    public string $amendField = 'diagnosis';
    public string $amendValue = '';
    public string $amendReason = '';
    public string $labTestId = '';

    public const LABELS = ['complaint' => 'Complaint', 'examination' => 'Examination', 'diagnosis' => 'Diagnosis', 'icd_code' => 'ICD-10 code', 'advice' => 'Advice',
        'follow_up_on' => 'Follow-up', 'bp_systolic' => 'BP systolic', 'bp_diastolic' => 'BP diastolic', 'pulse' => 'Pulse', 'temperature' => 'Temperature (°F)',
        'weight' => 'Weight (kg)', 'sugar' => 'Blood sugar (mg/dL)'];

    public function mount(Visit $visit): void
    {
        abort_unless(PatientScope::allows(Auth::user(), Patient::findOrFail($visit->patient_id)), 404);
        $this->visitId = $visit->id;
        $this->fillForm($visit);
        AuditTrail::record($visit, AccessAction::Viewed);
    }

    public function save(bool $quiet = false): void
    {
        $this->validate(collect(Visits::rules())->mapWithKeys(fn ($r, $k) => ['form.'.$k => $r])->all(), [], collect(self::LABELS)->mapWithKeys(fn ($l, $k) => ['form.'.$k => $l])->all());

        try {
            Visits::save($this->visit(), $this->form, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all());

            return;
        }

        if (! $quiet) {
            $this->toastSuccess('Saved.');
        }
    }

    public function sign(): void
    {
        $this->save(true);

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        Visits::sign($this->visit(), Auth::user());
        $this->toastSuccess('Signed. Changes from now on are amendments.');
    }

    public function pickIcd(string $code): void
    {
        $this->form['icd_code'] = $code;
        $this->form['icd_label'] = Icd10::label($code);
        $this->icdSearch = '';
    }

    public function openAmend(string $field): void
    {
        abort_unless(array_key_exists($field, self::LABELS), 404);
        $this->amendField = $field;
        $value = $this->visit()->getAttribute($field);
        $this->amendValue = $value instanceof CarbonInterface ? $value->toDateString() : (string) $value;
        $this->amendReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'visit-amend');
    }

    public function amend(): void
    {
        $value = $this->amendField === 'icd_code' ? Icd10::normalize($this->amendValue) : trim($this->amendValue);

        try {
            if ($this->amendField === 'icd_code' && $value !== null && ! Icd10::isValid($value)) {
                throw ValidationException::withMessages(['amendValue' => 'That isn\'t an ICD-10 code (like J06.9).']);
            }

            ClinicalRecords::amend($this->visit(), $this->amendField, $value, $this->amendReason, Auth::user(), null, self::LABELS[$this->amendField]);

            if ($this->amendField === 'icd_code') {
                ClinicalRecords::amendQuietly($this->visit(), ['icd_label' => Icd10::label($value)]);
            }
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [['reason' => 'amendReason', 'value' => 'amendValue'][$k] ?? $k => $m])->all());

            return;
        }

        $this->fillForm($this->visit());
        $this->dispatch('close-modal', name: 'visit-amend');
        $this->toastSuccess('Amended. The original is kept beside it.');
    }

    public function togglePrivate(): void
    {
        $visit = $this->visit();
        Visits::setPrivate($visit, ! $visit->is_private, Auth::user());
        $this->toastSuccess($visit->is_private ? 'Kept off the patient\'s online link.' : 'Allowed on the patient\'s online link.');
    }

    public function orderTest(): void
    {
        $this->validate(['labTestId' => ['required']], ['labTestId.required' => 'Choose a test.']);
        $visit = $this->visit();
        LabOrders::order($visit->patient, LabTest::findOrFail((int) $this->labTestId), $visit, null, $visit->employee_id, Auth::user());
        $this->labTestId = '';
        $this->toastSuccess('Test ordered.');
    }

    protected function visit(): Visit
    {
        return Visit::with('patient', 'employee:id,name')->findOrFail($this->visitId);
    }

    protected function fillForm(Visit $visit): void
    {
        $this->form = collect(Visits::RECORD_FIELDS)->mapWithKeys(fn ($f) => [$f => $f === 'follow_up_on' ? $visit->follow_up_on?->toDateString() ?? '' : (string) $visit->getAttribute($f)])->all();
    }

    public function with(): array
    {
        $visit = $this->visit();
        $shop = Auth::user()->shop;

        return [
            'visit' => $visit,
            'patient' => $visit->patient,
            'amendments' => ClinicalRecords::amendments($visit),
            'icdMatches' => mb_strlen($this->icdSearch) >= 2 ? Icd10::search($this->icdSearch, 8) : [],
            'labOn' => $shop->usesTool(HealthTool::LabOrders),
            'labTests' => $shop->usesTool(HealthTool::LabOrders) ? LabTest::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']) : collect(),
            'labOrders' => $visit->labOrders()->get(),
            'earlier' => Visit::query()->with('employee:id,name')->where('patient_id', $visit->patient_id)->whereKeyNot($visit->id)->latest('visited_at')->limit(5)->get(),
            'linkOn' => $shop->usesTool(HealthTool::ResultsLink),
            'labels' => self::LABELS,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$visit->number().' · '.$visit->visited_at->timezone('Asia/Karachi')->format('d M Y g:i A').' · '.($visit->employee?->name ?? 'No doctor')">
            {{ $patient->name }} <span class="text-base font-normal text-ink-faint">{{ $patient->mr_no }}{{ $patient->ageSexLabel() ? ' · '.$patient->ageSexLabel() : '' }}</span>
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('patients.records', $patient) }}" wire:navigate>All records</x-ui.button>
                <x-ui.button variant="secondary" href="{{ route('opd.index') }}" wire:navigate>OPD</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if ($patient->allergies || $patient->conditions)
        <x-ui.alert variant="warning" class="mb-4">
            @if ($patient->allergies)<p><strong>Allergies:</strong> {{ $patient->allergies }}</p>@endif
            @if ($patient->conditions)<p><strong>Conditions:</strong> {{ $patient->conditions }}</p>@endif
        </x-ui.alert>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            @if ($visit->isSigned())
                @include('livewire.visits.partials.signed-record')
            @else
                @include('livewire.visits.partials.record-form')
            @endif

            <livewire:visits.prescription :visit-id="$visit->id" :key="'rx-'.$visit->id" />
        </div>

        <div class="space-y-4">
            @if ($linkOn)
                <x-ui.card class="p-4 text-sm">
                    <label class="flex items-center gap-2">
                        <input type="checkbox" @checked($visit->is_private) wire:click="togglePrivate" class="rounded border-line-strong" data-private>
                        Don't make this visit available online
                    </label>
                    <p class="mt-1 text-xs text-ink-faint">Its prescription and reports stay off the patient's link.</p>
                </x-ui.card>
            @endif

            @if ($labOn)
                <x-ui.card class="p-4">
                    <h3 class="mb-2 text-sm font-semibold text-ink">Tests</h3>
                    @foreach ($labOrders as $order)
                        <a href="{{ route('lab.show', $order) }}" class="flex justify-between py-1 text-sm hover:text-link" wire:navigate wire:key="lab-{{ $order->id }}">
                            <span>{{ $order->test_name }}</span><span class="text-ink-faint">{{ $order->status->label() }}</span>
                        </a>
                    @endforeach
                    <form wire:submit="orderTest" class="mt-2 flex gap-2">
                        <x-ui.select wire:model="labTestId" aria-label="Test">
                            <option value="">Order a test…</option>
                            @foreach ($labTests as $test)
                                <option value="{{ $test->id }}">{{ $test->name }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.button size="sm" type="submit">Order</x-ui.button>
                    </form>
                    <x-ui.error :messages="$errors->get('labTestId')" />
                </x-ui.card>
            @endif

            <x-ui.card class="p-4">
                <h3 class="mb-2 text-sm font-semibold text-ink">Earlier visits</h3>
                @forelse ($earlier as $e)
                    <a href="{{ route('visits.show', $e) }}" class="block py-1 text-sm hover:text-link" wire:navigate wire:key="e-{{ $e->id }}">
                        {{ $e->visited_at->timezone('Asia/Karachi')->format('d M Y') }} · {{ $e->icd_code ? $e->icd_code.' '.$e->icd_label : 'No code' }}
                    </a>
                @empty
                    <p class="text-sm text-ink-faint">First visit.</p>
                @endforelse
            </x-ui.card>
        </div>
    </div>

    <x-ui.modal name="visit-amend">
        <form wire:submit="amend" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Amend {{ strtolower($labels[$amendField] ?? '') }}</h2>
            <p class="text-sm text-ink-muted">The signed text stays on the record, with this correction dated beside it.</p>
            <x-ui.field label="Corrected" name="amendValue" for="amendValue">
                @if (in_array($amendField, ['complaint', 'examination', 'diagnosis', 'advice'], true))
                    <textarea wire:model="amendValue" id="amendValue" rows="4" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
                @else
                    <x-ui.input wire:model="amendValue" id="amendValue" :type="$amendField === 'follow_up_on' ? 'date' : 'text'" />
                @endif
            </x-ui.field>
            <x-ui.field label="Why" name="amendReason" for="amendReason"><x-ui.input wire:model="amendReason" id="amendReason" required /></x-ui.field>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" type="button" x-on:click="$dispatch('close-modal', { name: 'visit-amend' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Amend</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
