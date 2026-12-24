<?php

use App\Actions\MedicoLegalCases;
use App\Enums\HealthTool;
use App\Enums\MlcCaseType;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Doctor;
use App\Models\EmergencyArrival;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * Raising a medico-legal case from an ER arrival or an admission, or filling
 * in and correcting one on the MLC register. A blank filled in later (the
 * officer's details) needs no reason; changing what was written does.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public ?int $patientId = null;
    #[Locked]
    public ?int $admissionId = null;
    #[Locked]
    public ?int $arrivalId = null;
    #[Locked]
    public ?int $caseId = null;

    /** @var array<string, string> */
    public array $form = [];

    public string $reason = '';

    #[On('open-mlc-form')]
    public function open(?int $patientId = null, ?int $admissionId = null, ?int $arrivalId = null, ?int $caseId = null): void
    {
        $case = $caseId ? MedicoLegalCase::findOrFail($caseId) : null;
        $patient = Patient::findOrFail($case?->patient_id ?? $patientId);
        ChartAccess::authorize(Auth::user(), $patient, HealthTool::Emergency);

        $this->patientId = $patient->id;
        $this->caseId = $case?->id;
        $this->admissionId = $case ? null : ($admissionId ? Admission::where('patient_id', $patient->id)->findOrFail($admissionId)->id : null);
        $this->arrivalId = $case ? null : ($arrivalId ? EmergencyArrival::where('patient_id', $patient->id)->findOrFail($arrivalId)->id : null);
        $at = fn ($t) => $t?->timezone(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i') ?? '';
        $this->form = $case
            ? collect(MedicoLegalCases::LABELS)->keys()->mapWithKeys(fn ($f) => [$f => match (true) {
                in_array($f, ['incident_at', 'police_informed_at'], true) => $at($case->{$f}),
                $f === 'case_type' => $case->case_type->value,
                default => (string) $case->{$f},
            }])->all()
            : ['case_type' => '', 'brought_by' => (string) ($arrivalId ? EmergencyArrival::find($arrivalId)?->brought_by : '')];
        $this->reason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'mlc-form');
    }

    public function save(): void
    {
        $patient = Patient::findOrFail($this->patientId);
        ChartAccess::authorize(Auth::user(), $patient, HealthTool::Emergency);

        try {
            if ($this->caseId) {
                $changed = MedicoLegalCases::correct(MedicoLegalCase::findOrFail($this->caseId), $this->form, $this->reason, Auth::user());
                $message = $changed ? 'MLC updated. Earlier values are kept beside it.' : 'Nothing changed.';
            } else {
                $case = MedicoLegalCases::open($patient, $this->form, $this->arrivalId ? EmergencyArrival::findOrFail($this->arrivalId) : null,
                    $this->admissionId ? Admission::findOrFail($this->admissionId) : null, Auth::user());
                $message = 'On the MLC register as '.$case->mlc_no.'. Inform the police station.';
            }
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, ['case', 'reason'], true) ? $k : 'form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'mlc-form');
        $this->dispatch('register-saved');
        $this->toastSuccess($message);
    }

    public function with(): array
    {
        return [
            'patient' => $this->patientId ? Patient::find($this->patientId, ['id', 'name', 'mr_no']) : null,
            'case' => $this->caseId ? MedicoLegalCase::find($this->caseId, ['id', 'mlc_no']) : null,
            'doctors' => $this->patientId ? Doctor::query()->with('employee:id,name')->where('is_active', true)->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-ui.modal name="mlc-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-mlc-form>
            <h2 class="text-lg font-bold text-ink">{{ $case ? $case->mlc_no : 'Medico-legal case' }} · {{ $patient?->name }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Kind of case" name="form.case_type" for="mlcType">
                    <div wire:key="sel-form.case_type-{{ $form['case_type'] ?? '' }}">
                        <x-ui.select wire:model="form.case_type" id="mlcType">
                            <option value="">Choose</option>
                            @foreach (MlcCaseType::cases() as $t)
                                <option value="{{ $t->value }}">{{ $t->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="When it happened" name="form.incident_at" for="mlcWhen"><x-ui.input type="datetime-local" wire:model="form.incident_at" id="mlcWhen" /></x-ui.field>
                <x-ui.field label="Brought by" name="form.brought_by" for="mlcBy"><x-ui.input wire:model="form.brought_by" id="mlcBy" /></x-ui.field>
                <x-ui.field label="Medical officer" name="form.employee_id" for="mlcDoctor">
                    <div wire:key="sel-form.employee_id-{{ $form['employee_id'] ?? '' }}">
                        <x-ui.select wire:model="form.employee_id" id="mlcDoctor">
                            <option value="">Not yet</option>
                            @foreach ($doctors as $d)
                                <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <div class="grid gap-3 border-t border-line pt-4 sm:grid-cols-2">
                <x-ui.field label="Police station" name="form.police_station" for="mlcPs"><x-ui.input wire:model="form.police_station" id="mlcPs" /></x-ui.field>
                <x-ui.field label="Police informed at" name="form.police_informed_at" for="mlcInformed">
                    <x-ui.input type="datetime-local" wire:model="form.police_informed_at" id="mlcInformed" />
                </x-ui.field>
                <x-ui.field label="Officer" name="form.officer_name" for="mlcOfficer"><x-ui.input wire:model="form.officer_name" id="mlcOfficer" /></x-ui.field>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Rank" name="form.officer_rank" for="mlcRank"><x-ui.input wire:model="form.officer_rank" id="mlcRank" placeholder="ASI" /></x-ui.field>
                    <x-ui.field label="Belt / badge no." name="form.officer_number" for="mlcBelt"><x-ui.input wire:model="form.officer_number" id="mlcBelt" /></x-ui.field>
                </div>
                <x-ui.field label="Docket / rapat no." name="form.docket_no" for="mlcDocket"><x-ui.input wire:model="form.docket_no" id="mlcDocket" /></x-ui.field>
            </div>
            <x-ui.field label="Findings (injuries, examination)" name="form.findings" for="mlcFindings" help="Kept encrypted.">
                <textarea wire:model="form.findings" id="mlcFindings" rows="3"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            @if ($case)
                <x-ui.field label="Why are you changing it?" name="reason" for="mlcReason" help="Needed only to change something already written; filling a blank needs none.">
                    <x-ui.input wire:model="reason" id="mlcReason" />
                </x-ui.field>
            @endif
            <x-ui.error :messages="$errors->get('case')" />
            <div class="flex justify-end"><x-ui.button type="submit">{{ $case ? 'Save' : 'Put on the MLC register' }}</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
