<?php

use App\Actions\Appointments;
use App\Actions\Opd;
use App\Actions\Patients;
use App\Actions\Visits;
use App\Enums\AppointmentStatus;
use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\BillsVisits;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Visit;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The OPD board: the day's appointments and walk-in tokens, per doctor.
 * The desk books, marks arrivals, prints token slips and bills; a doctor
 * calls the next patient in (their visit record opens). A doctor limited
 * to their own patients starts on their own queue. No polling here: the
 * clinical session's idle timeout counts on it.
 */
new #[Layout('layouts.app')] #[Title('OPD')] class extends Component
{
    use BillsVisits, PicksPaymentMethod, Toasts;

    #[Url(except: '')]
    public string $day = '';

    #[Url(except: '')]
    public string $doctor = '';

    public string $patientSearch = '';
    public ?int $patientId = null;
    public string $bookDoctor = '';
    public string $bookDate = '';
    public string $bookTime = '';
    public string $notes = '';

    public ?int $linkingId = null;

    public function mount(): void
    {
        $this->day = $this->day ?: now('Asia/Karachi')->toDateString();

        if ($this->doctor === '' && PatientScope::isLimited(Auth::user()) && ($own = PatientScope::employeeIdFor(Auth::user()))) {
            $this->doctor = (string) $own;
        }

        if ($patient = request()->integer('patient')) {
            $this->openBook(Patient::findOrFail($patient)->id);
        }
    }

    public function openBook(?int $patientId = null): void
    {
        $this->reset(['patientSearch', 'bookTime', 'notes']);
        $this->patientId = $patientId;
        $this->bookDoctor = $this->doctor;
        $this->bookDate = $this->day;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'opd-book');
    }

    public function choosePatient(int $id): void
    {
        if ($this->linkingId !== null) {
            $appointment = Appointment::findOrFail($this->linkingId);
            $patient = Patient::findOrFail($id);
            $appointment->update(['patient_id' => $patient->id, 'customer_id' => $patient->customer_id]);
            $this->linkingId = null;
            $this->dispatch('close-modal', name: 'opd-link');
            $this->toastSuccess('Linked to '.$patient->name.'.');

            return;
        }

        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function book(): void
    {
        $this->validate(['patientId' => ['required'], 'bookDoctor' => ['required'], 'bookDate' => ['required', 'date']], ['patientId.required' => 'Choose the patient.', 'bookDoctor.required' => 'Choose the doctor.']);

        try {
            $appointment = Opd::book(Patient::findOrFail($this->patientId), (int) $this->bookDoctor, $this->bookDate, $this->bookTime ?: null, $this->notes ?: null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'opd-book');
        $this->toastSuccess(Opd::tokenLabel($appointment).' booked.');
    }

    public function arrived(int $id): void
    {
        $this->act(fn () => Opd::arrived(Appointment::findOrFail($id)), 'Marked arrived.');
    }

    public function mark(int $id, string $status): void
    {
        $this->act(fn () => Appointments::move(Appointment::findOrFail($id), AppointmentStatus::from($status)), 'Updated.');
    }

    /** The doctor calls the patient in: their visit record opens. */
    public function see(int $id): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::HealthClinical) && Auth::user()->shop->usesTool(HealthTool::Consultations), 403);
        $appointment = Appointment::findOrFail($id);
        abort_if($appointment->patient_id === null, 404);

        try {
            $visit = Visits::start(Patient::findOrFail($appointment->patient_id), null, $appointment, Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('visits.show', $visit, navigate: true);
    }

    public function openLink(int $id): void
    {
        $this->linkingId = Appointment::findOrFail($id)->id;
        $this->patientSearch = '';
        $this->dispatch('open-modal', name: 'opd-link');
    }

    protected function act(callable $action, string $message): void
    {
        try {
            $action();
            $this->toastSuccess($message);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $user = Auth::user();
        $doctors = Doctor::query()->with('employee:id,name')->where('is_active', true)->get()->sortBy(fn ($d) => $d->employee?->name)->values();
        $appointments = Appointment::query()->with(['services', 'patient:id,name,mr_no,customer_id', 'employee:id,name'])
            ->whereDate('appointment_date', $this->day)
            ->whereIn('employee_id', $doctors->pluck('employee_id'))
            ->when($this->doctor !== '', fn ($q) => $q->where('employee_id', (int) $this->doctor))
            ->orderByRaw('starts_at IS NULL, starts_at')->orderBy('queue_number')->get();
        $visits = Visit::query()->whereIn('appointment_id', $appointments->modelKeys())->get(['id', 'appointment_id', 'sale_id'])->keyBy('appointment_id');

        return [
            'doctors' => $doctors,
            'byDoctor' => $appointments->groupBy('employee_id'),
            'visits' => $visits,
            'canSee' => $user->hasAccessTo(ShopScreen::HealthClinical) && $user->shop->usesTool(HealthTool::Consultations),
            'canDesk' => $user->hasAccessTo(ShopScreen::HealthDesk),
            'chosenPatient' => $this->patientId ? Patient::find($this->patientId) : null,
            'patientMatches' => mb_strlen($this->patientSearch) >= 2 ? Patients::search($user->shop_id, $this->patientSearch)->orderBy('name')->limit(8)->get() : collect(),
        ] + $this->billViewData();
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Appointments and walk-in tokens, per doctor">OPD</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="Day" for="day"><x-ui.input type="date" wire:model.live="day" id="day" /></x-ui.field>
        <x-ui.field label="Doctor" for="doctorFilter" class="w-56">
            <x-ui.select wire:model.live="doctor" id="doctorFilter">
                <option value="">All doctors</option>
                @foreach ($doctors as $d)
                    <option value="{{ $d->employee_id }}">{{ $d->displayName() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>
        @if ($canDesk)
            <x-ui.button class="ml-auto" wire:click="openBook" data-book>Book / Token</x-ui.button>
        @endif
    </div>

    @if ($doctors->isEmpty())
        <x-ui.empty-state title="No doctors yet" description="Add your doctors in Health Setup, with their fee, before booking." />
    @else
        <div class="grid gap-4 lg:grid-cols-2">
            @foreach ($doctors->when($doctor !== '', fn ($c) => $c->where('employee_id', (int) $doctor)) as $d)
                <x-ui.card class="p-4" wire:key="doc-{{ $d->id }}" data-doctor-queue="{{ $d->employee_id }}">
                    <h3 class="mb-2 font-semibold text-ink">{{ $d->displayName() }} <span class="text-sm font-normal text-ink-faint">· Rs {{ number_format((float) $d->consultation_fee) }}</span></h3>
                    @forelse ($byDoctor->get($d->employee_id, collect()) as $a)
                        @php($visit = $visits->get($a->id))
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line py-2 text-sm last:border-0" wire:key="ap-{{ $a->id }}">
                            <div>
                                <span class="font-semibold">{{ Opd::tokenLabel($a) }}</span>
                                @if ($a->patient)
                                    · <a href="{{ route('patients.show', $a->patient_id) }}" class="text-link hover:underline" wire:navigate>{{ $a->patient->name }}</a>
                                    <span class="text-xs text-ink-faint">{{ $a->patient->mr_no }}</span>
                                @else
                                    · {{ $a->whoName() }} <span class="text-xs text-warning">not linked to a patient</span>
                                @endif
                                <span class="ml-1"><x-ui.badge>{{ $a->status->label() }}</x-ui.badge></span>
                            </div>
                            <div class="flex flex-wrap gap-1">
                                @if ($a->patient_id === null && $canDesk)
                                    <x-ui.button size="sm" variant="secondary" wire:click="openLink({{ $a->id }})">Link patient</x-ui.button>
                                @endif
                                @if ($a->status === AppointmentStatus::Booked && $canDesk)
                                    <x-ui.button size="sm" variant="secondary" wire:click="arrived({{ $a->id }})">Arrived</x-ui.button>
                                @endif
                                @if ($a->status->isOpen() && $a->patient_id && $canSee)
                                    <x-ui.button size="sm" wire:click="see({{ $a->id }})" data-see="{{ $a->id }}">{{ $visit ? 'Open record' : 'See patient' }}</x-ui.button>
                                @endif
                                @if ($a->status->isOpen() && $a->patient_id && $canDesk)
                                    <x-ui.button size="sm" variant="secondary" wire:click="openBill({{ $a->id }})" data-bill="{{ $a->id }}">Bill</x-ui.button>
                                @endif
                                @if ($visit?->sale_id && $canDesk)
                                    <x-ui.button size="sm" variant="ghost" href="{{ route('sales.show', $visit->sale_id) }}" wire:navigate>Receipt</x-ui.button>
                                @endif
                                @if ($canDesk)
                                    <x-ui.button size="sm" variant="ghost" href="{{ route('health.print', ['kind' => 'token', 'id' => $a->id]) }}" target="_blank">Slip</x-ui.button>
                                @endif
                                @if (in_array($a->status, [AppointmentStatus::Booked, AppointmentStatus::Waiting], true) && $canDesk)
                                    <x-ui.button size="sm" variant="ghost" wire:click="mark({{ $a->id }}, 'no_show')">No-show</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="mark({{ $a->id }}, 'cancelled')" wire:confirm="Cancel this booking?">Cancel</x-ui.button>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-ink-faint">Nobody booked for this day.</p>
                    @endforelse
                </x-ui.card>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="opd-book" max-width="lg">
        <form wire:submit="book" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Book a doctor</h2>
            @if ($chosenPatient)
                <p class="text-sm">For <strong>{{ $chosenPatient->name }}</strong> · {{ $chosenPatient->mr_no }} <button type="button" class="text-link hover:underline" wire:click="$set('patientId', null)">change</button></p>
            @else
                <x-ui.field label="Patient" name="patientId" for="patientSearch" help="MR no., name, phone or CNIC. New patients are registered on Patients.">
                    <x-ui.input wire:model.live.debounce.300ms="patientSearch" id="patientSearch" />
                </x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded-lg px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <x-ui.field label="Doctor" name="bookDoctor" for="bookDoctor">
                <x-ui.select wire:model="bookDoctor" id="bookDoctor">
                    <option value="">Choose</option>
                    @foreach ($doctors as $d)
                        <option value="{{ $d->employee_id }}">{{ $d->displayName() }} · Rs {{ number_format((float) $d->consultation_fee) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Day" name="bookDate" for="bookDate"><x-ui.input type="date" wire:model="bookDate" id="bookDate" /></x-ui.field>
                <x-ui.field label="Time" name="time" for="bookTime" help="Leave empty for a walk-in token."><x-ui.input type="time" wire:model="bookTime" id="bookTime" /></x-ui.field>
            </div>
            <x-ui.field label="Note for the desk" name="notes" for="notes"><x-ui.input wire:model="notes" id="notes" /></x-ui.field>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" type="button" x-on:click="$dispatch('close-modal', { name: 'opd-book' })">Cancel</x-ui.button>
                <x-ui.button type="submit">{{ $bookTime ? 'Book' : 'Give token' }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="opd-link">
        <div class="space-y-3 p-6">
            <h2 class="text-lg font-bold text-ink">Which patient is this booking for?</h2>
            <x-ui.field label="Find the patient" for="linkSearch"><x-ui.input wire:model.live.debounce.300ms="patientSearch" id="linkSearch" /></x-ui.field>
            @foreach ($patientMatches as $m)
                <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded-lg px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
            @endforeach
            <p class="text-xs text-ink-muted">Not registered yet? Register them on Patients first.</p>
        </div>
    </x-ui.modal>

    <livewire:shop-accounts.quick-create />
    <x-health.bill-visit-modal :bill-total="$billTotal" :procedures="$procedures" :bill-labs="$billLabs" :payment-accounts="$paymentAccounts" :payment-method="$paymentMethod" />
</div>
