<?php

use App\Actions\BloodBank;
use App\Actions\Patients;
use App\Enums\BloodComponent;
use App\Enums\BloodGroup;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodRequestUrgency;
use App\Livewire\Concerns\Toasts;
use App\Models\BloodIssue;
use App\Models\BloodRequest;
use App\Models\Doctor;
use App\Models\Patient;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Doctors' requests for blood, open ones first (emergency at the top). A new
 * request is for a patient the user may see (a doctor limited to their own
 * patients sees only theirs); it ties itself to the patient's admission or
 * their wait in the ER.
 */
new #[Layout('layouts.app')] #[Title('Blood Requests')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(except: 'open')]
    public string $status = 'open';

    #[Url(as: 'patient', except: null)]
    public ?int $forPatient = null;

    public string $patientSearch = '';
    public ?int $patientId = null;

    /** @var array<string, string> */
    public array $form = [];

    public function mount(): void
    {
        if ($this->forPatient !== null) {
            $this->openNew($this->forPatient);
            $this->forPatient = null;
        }
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function openNew(?int $patientId = null): void
    {
        $mine = PatientScope::employeeIdFor(Auth::user());
        $this->patientId = $patientId !== null ? $this->patient($patientId)->id : null;
        $this->patientSearch = '';
        $this->form = ['component' => BloodComponent::PackedCells->value, 'units' => '1', 'urgency' => BloodRequestUrgency::Routine->value, 'indication' => '',
            'employee_id' => $mine && Doctor::query()->where('employee_id', $mine)->exists() ? (string) $mine : '', 'patient_group' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-request');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = $this->patient($id)->id;
        $this->patientSearch = '';
    }

    public function save(): void
    {
        if ($this->patientId === null) {
            $this->addError('patient', 'Choose the patient.');

            return;
        }

        try {
            $request = BloodBank::request($this->patient($this->patientId), $this->form, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-request');
        $this->redirectRoute('blood-bank.request', $request, navigate: true);
    }

    protected function patient(int $id): Patient
    {
        $patient = Patient::findOrFail($id);
        abort_unless(PatientScope::allows(Auth::user(), $patient), 404);

        return $patient;
    }

    public function with(): array
    {
        $user = Auth::user();
        $visible = PatientScope::apply(Patient::query(), $user)->select('patients.id');
        $requests = BloodRequest::query()->with('patient:id,name,mr_no', 'employee:id,name')->whereIn('patient_id', $visible)
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->orderByRaw("FIELD(urgency, 'emergency', 'urgent', 'routine')")->latest('requested_at')->paginate(25);
        $issued = BloodIssue::query()->whereIn('blood_request_id', $requests->pluck('id'))->whereNull('returned_at')
            ->selectRaw('blood_request_id, COUNT(*) as n')->groupBy('blood_request_id')->pluck('n', 'blood_request_id');
        $typed = trim($this->patientSearch);

        return [
            'requests' => $requests,
            'issued' => $issued,
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'matches' => mb_strlen($typed) >= 2
                ? PatientScope::apply(Patients::search($user->shop_id, $typed), $user)->orderBy('name')->limit(6)->get(['patients.id', 'name', 'mr_no'])
                : collect(),
            'chosen' => $this->patientId ? Patient::find($this->patientId, ['id', 'name', 'mr_no']) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Doctors' requests: group the patient, cross-match, issue.">Blood requests</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="blood-bank" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <x-ui.segmented wire:model.live="status" name="status" label="Show"
            :options="['open' => 'Open', 'done' => 'All issued', 'cancelled' => 'Cancelled', 'all' => 'All']" class="w-full max-w-md" />
        <x-ui.button wire:click="openNew" data-new-blood-request>New request</x-ui.button>
    </div>

    @if ($requests->isEmpty())
        <x-ui.empty-state title="No requests here" description="A doctor's request for blood for a patient starts here." />
    @else
        <x-ui.table :headers="['Request', 'Patient', 'Wanted', 'Group', 'Issued', '']" stack data-bb-requests>
            @foreach ($requests as $r)
                <x-ui.table-row wire:key="r-{{ $r->id }}">
                    <x-ui.table-cell label="Request" primary>
                        <span class="font-semibold">{{ $r->request_no }}</span>
                        <span class="block text-xs text-ink-faint">{{ $r->requested_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }} · Dr {{ $r->employee?->name }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Patient">{{ $r->patient?->name }} <span class="block text-xs text-ink-faint">{{ $r->patient?->mr_no }}</span></x-ui.table-cell>
                    <x-ui.table-cell label="Wanted">
                        {{ $r->units }} × {{ $r->component->label() }}
                        <x-ui.badge :variant="$r->urgency->badge()">{{ $r->urgency->label() }}</x-ui.badge>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Group">{{ $r->patient_group?->label() ?? 'Not grouped' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Issued">
                        {{ $issued->get($r->id, 0) }} of {{ $r->units }}
                        <x-ui.badge :variant="$r->status->badge()">{{ $r->status->label() }}</x-ui.badge>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        <x-ui.button size="sm" variant="secondary" href="{{ route('blood-bank.request', $r) }}" wire:navigate data-open-request>Open</x-ui.button>
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $requests->links() }}</div>
    @endif

    <x-ui.modal name="bb-request" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-request-form>
            <h2 class="text-lg font-bold text-ink">Request blood</h2>
            @if ($chosen)
                <p class="text-sm">For <strong>{{ $chosen->name }}</strong> <span class="text-ink-faint">{{ $chosen->mr_no }}</span>
                    <button type="button" class="ml-2 text-link hover:underline" wire:click="$set('patientId', null)">Change</button></p>
            @else
                <x-ui.field label="Patient" name="patient" for="rqPatient">
                    <x-ui.input wire:model.live.debounce.300ms="patientSearch" id="rqPatient" placeholder="Name, MR no., phone or CNIC" />
                </x-ui.field>
                @foreach ($matches as $m)
                    <button type="button" class="block w-full rounded-lg px-3 py-2 text-left text-sm hover:bg-surface-sunken" wire:click="choosePatient({{ $m->id }})"
                        wire:key="m-{{ $m->id }}">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Component" name="form.component" for="rqComp">
                    <div wire:key="sel-form.component-{{ $form['component'] ?? '' }}">
                        <x-ui.select wire:model="form.component" id="rqComp">
                            @foreach (BloodComponent::cases() as $c)
                                <option value="{{ $c->value }}">{{ $c->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Units" name="form.units" for="rqUnits"><x-ui.input type="number" min="1" max="20" wire:model="form.units" id="rqUnits" /></x-ui.field>
                <x-ui.field label="How soon" name="form.urgency" for="rqUrg">
                    <div wire:key="sel-form.urgency-{{ $form['urgency'] ?? '' }}">
                        <x-ui.select wire:model="form.urgency" id="rqUrg">
                            @foreach (BloodRequestUrgency::cases() as $u)
                                <option value="{{ $u->value }}">{{ $u->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Requesting doctor" name="form.employee_id" for="rqDoc">
                    <div wire:key="sel-form.employee_id-{{ $form['employee_id'] ?? '' }}">
                        <x-ui.select wire:model="form.employee_id" id="rqDoc">
                            <option value="">Choose the doctor</option>
                            @foreach ($doctors as $d)
                                <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Patient's group, if already known" name="form.patient_group" for="rqGroup">
                    <div wire:key="sel-form.patient_group-{{ $form['patient_group'] ?? '' }}">
                        <x-ui.select wire:model="form.patient_group" id="rqGroup">
                            <option value="">The bank groups them</option>
                            @foreach (BloodGroup::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <x-ui.field label="Why (indication, Hb)" name="form.indication" for="rqWhy" help="Kept encrypted.">
                <textarea wire:model="form.indication" id="rqWhy" rows="2"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Send to the bank</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
