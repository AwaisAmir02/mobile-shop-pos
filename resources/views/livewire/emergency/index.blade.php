<?php

use App\Actions\EmergencyArrivals;
use App\Actions\Patients;
use App\Enums\ArrivalMode;
use App\Enums\EmergencyOutcome;
use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Enums\TriagePriority;
use App\Livewire\Concerns\BillsVisits;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\DeathRecord;
use App\Models\Doctor;
use App\Models\EmergencyArrival;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The emergency room register. The desk logs who arrived, when and how
 * (registering a patient on the spot if need be); clinical staff set the
 * triage colour, take the patient, write the complaint and close the
 * arrival with what happened next. Admitting from the bed board closes it as
 * admitted. Patients waiting are listed most urgent first; the day's closed
 * arrivals below. The complaint is shown to clinical staff only. Taking a
 * patient opens their visit (the ER doctor's record); the desk bills it.
 */
new #[Layout('layouts.app')] #[Title('Emergency')] class extends Component
{
    use BillsVisits, PicksPaymentMethod, Toasts, WithPagination;

    #[Url]
    public string $day = '';

    public string $patientSearch = '';
    public ?int $patientId = null;
    /** @var array<string, string> */
    public array $newPatient = [];
    /** @var array<string, string> */
    public array $arrival = [];

    public ?int $actionId = null;
    public string $doctorId = '';
    public string $complaint = '';
    public string $outcome = 'discharged';
    public string $referredTo = '';

    public function mount(): void
    {
        $this->day = $this->day ?: now(DoseSchedule::TIMEZONE)->toDateString();
    }

    public function openLog(): void
    {
        $this->reset(['patientSearch', 'patientId']);
        $this->newPatient = ['name' => '', 'gender' => '', 'age' => '', 'phone' => ''];
        $this->arrival = ['arrival_mode' => ArrivalMode::WalkIn->value, 'brought_by' => '', 'arrived_at' => now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i'),
            'triage' => '', 'complaint' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'er-log');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function log(): void
    {
        $user = Auth::user();
        $fields = $this->arrival;

        if (! $this->clinical()) {
            unset($fields['triage'], $fields['complaint']);
        }

        try {
            $patient = $this->patientId
                ? Patient::findOrFail($this->patientId)
                : Patients::register($user->shop_id, array_filter($this->newPatient, fn ($v) => $v !== ''));
            $arrival = EmergencyArrivals::log($patient, $fields, $user);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, ['name', 'gender', 'age', 'phone'], true) ? 'newPatient.'.$k
                : ($k === 'patient' ? $k : 'arrival.'.$k) => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'er-log');
        $this->toastSuccess($arrival->er_no.' logged.');
    }

    public function setTriage(int $id, string $priority): void
    {
        $this->attempt($id, fn (EmergencyArrival $a) => EmergencyArrivals::triage($a, TriagePriority::from($priority), Auth::user()), 'Triage set.');
    }

    public function openAction(int $id, string $modal): void
    {
        $arrival = $this->arrivalFor($id, $modal !== 'er-take');
        $this->actionId = $arrival->id;
        $mine = PatientScope::employeeIdFor(Auth::user());
        $this->doctorId = (string) ($arrival->employee_id ?? ($mine && Doctor::query()->where('employee_id', $mine)->exists() ? $mine : ''));
        $this->complaint = (string) $arrival->complaint;
        $this->outcome = EmergencyOutcome::Discharged->value;
        $this->referredTo = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal);
    }

    public function take(): void
    {
        abort_unless($this->clinical(), 403);
        $this->validate(['doctorId' => ['required']], ['doctorId.required' => 'Choose the doctor.']);
        $this->attempt($this->actionId, fn (EmergencyArrival $a) => EmergencyArrivals::see($a, (int) $this->doctorId, Auth::user()), 'Doctor assigned.', 'er-take', false);
    }

    public function saveComplaint(): void
    {
        $this->attempt($this->actionId, fn (EmergencyArrival $a) => EmergencyArrivals::note($a, $this->complaint, Auth::user()), 'Saved.', 'er-complaint');
    }

    public function close(): void
    {
        $outcome = EmergencyOutcome::from($this->outcome);
        $this->attempt($this->actionId, fn (EmergencyArrival $a) => EmergencyArrivals::close($a, $outcome, $this->referredTo, Auth::user()),
            $outcome->isDeath() ? 'Closed. Put the death on the register too.' : 'Closed.', 'er-close');
    }

    /** The desk bills the arrival's visit, opening one if the patient left before a doctor took them. */
    public function openErBill(int $id): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::HealthDesk), 403);
        $this->openVisitBill(EmergencyArrivals::visitFor(EmergencyArrival::findOrFail($id), Auth::user()));
    }

    #[On('register-saved')]
    public function registerSaved(): void {}

    protected function attempt(?int $id, callable $action, string $message, ?string $modal = null, bool $scoped = true): void
    {
        $arrival = $this->arrivalFor((int) $id, $scoped);

        try {
            $action($arrival);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        if ($modal) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($message);
    }

    /** An arrival a clinical user may act on; $scoped also asks the doctor's own-patients limit (taking a patient doesn't). */
    protected function arrivalFor(int $id, bool $scoped = true): EmergencyArrival
    {
        $arrival = EmergencyArrival::with('patient')->findOrFail($id);
        abort_unless($this->clinical(), 403);

        if ($scoped) {
            ChartAccess::authorize(Auth::user(), $arrival->patient, HealthTool::Emergency);
        }

        return $arrival;
    }

    protected function clinical(): bool
    {
        return Auth::user()->hasAccessTo(ShopScreen::HealthClinical);
    }

    public function with(): array
    {
        $user = Auth::user();
        $shop = $user->shop;
        $from = Carbon::parse($this->day, DoseSchedule::TIMEZONE)->startOfDay()->utc();
        $waiting = EmergencyArrival::query()->waiting()->with('patient:id,name,mr_no,gender,date_of_birth', 'employee:id,name', 'visit:id,sale_id')->orderBy('arrived_at')->get()
            ->sortBy(fn (EmergencyArrival $a) => [$a->triage?->rank() ?? 9, $a->arrived_at->getTimestamp()])->values();
        $closed = EmergencyArrival::query()->where('outcome', '!=', EmergencyOutcome::Waiting->value)
            ->whereBetween('arrived_at', [$from, $from->copy()->addDay()->subSecond()])
            ->with('patient:id,name,mr_no', 'employee:id,name', 'admission:id,admission_no', 'visit:id,sale_id')->orderByDesc('arrived_at')->paginate(25);
        $ids = $waiting->pluck('id')->merge($closed->pluck('id'));
        $patientIds = $waiting->pluck('patient_id')->merge($closed->pluck('patient_id'))->unique();
        $clinical = $this->clinical();
        $mlcOn = $shop->usesTool(HealthTool::Emergency);
        $deathsOn = $shop->usesTool(HealthTool::BirthsDeaths) && $clinical;
        $typed = trim($this->patientSearch);

        return [
            'waiting' => $waiting,
            'closed' => $closed,
            'clinical' => $clinical,
            'mine' => $clinical && PatientScope::isLimited($user)
                ? PatientScope::apply(Patient::query()->whereIn('patients.id', $patientIds)->select('patients.id'), $user)->pluck('id')->all()
                : null,
            'mlcs' => $clinical && $mlcOn ? MedicoLegalCase::query()->whereIn('emergency_arrival_id', $ids)->pluck('mlc_no', 'emergency_arrival_id') : collect(),
            'deaths' => $deathsOn ? DeathRecord::query()->whereIn('patient_id', $patientIds)->pluck('record_no', 'patient_id') : collect(),
            'deathsOn' => $deathsOn,
            'admitOn' => $shop->usesTool(HealthTool::Admissions) && $user->hasAccessTo(ShopScreen::HealthDesk),
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'matches' => mb_strlen($typed) >= 2 ? Patients::search($user->shop_id, $typed)->orderBy('name')->limit(6)->get(['id', 'name', 'mr_no']) : collect(),
            'chosen' => $this->patientId ? Patient::find($this->patientId, ['id', 'name', 'mr_no']) : null,
            'actionArrival' => $this->actionId ? EmergencyArrival::with('patient:id,name')->find($this->actionId) : null,
            'dayLabel' => Carbon::parse($this->day)->isToday() ? 'Today' : Carbon::parse($this->day)->format('D d M'),
            'billOn' => $user->hasAccessTo(ShopScreen::HealthDesk),
            'recordOn' => $shop->usesTool(HealthTool::Consultations),
        ] + $this->billViewData();
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Arrivals with their triage colour, and what happened next.">
            Emergency
        </x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="emergency" />

    <div class="mb-4 flex flex-wrap justify-end gap-2">
        <x-ui.button variant="secondary" wire:click="$refresh">Refresh</x-ui.button>
        <x-ui.button wire:click="openLog" data-log-arrival>Log arrival</x-ui.button>
    </div>

    @include('livewire.emergency.partials.waiting')

    <div class="mb-3 mt-6 flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-semibold text-ink">Left the ER · {{ $dayLabel }}</h3>
        <div class="w-44"><x-ui.input type="date" wire:model.live="day" aria-label="Day" /></div>
    </div>
    @include('livewire.emergency.partials.closed')

    @include('livewire.emergency.partials.modals')
    @if ($billOn)
        <x-health.bill-visit-modal :bill-total="$billTotal" :procedures="$procedures" :bill-labs="$billLabs" :payment-accounts="$paymentAccounts"
            :payment-method="$paymentMethod" :bill-on-admission="$billOnAdmission" />
    @endif
    @if ($clinical)
        <livewire:registers.mlc-form />
    @endif
    @if ($deathsOn)
        <livewire:registers.death-form />
    @endif
</div>
