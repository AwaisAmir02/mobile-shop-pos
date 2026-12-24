<?php

use App\Actions\BirthsDeaths;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\DeathRecord;
use App\Models\Doctor;
use App\Models\EmergencyArrival;
use App\Models\Patient;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use App\Support\Icd10;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * A death on the register, from the admission or the ER arrival it happened
 * in, or a correction to one: changing what was written takes a reason. The
 * cause is encrypted; its ICD-10 code is kept plain to count by.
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
    public ?int $recordId = null;

    /** @var array<string, string> */
    public array $form = [];

    public string $reason = '';
    public string $icdSearch = '';

    #[On('open-death-form')]
    public function open(?int $patientId = null, ?int $admissionId = null, ?int $arrivalId = null, ?int $recordId = null): void
    {
        $record = $recordId ? DeathRecord::findOrFail($recordId) : null;
        $patient = Patient::findOrFail($record?->patient_id ?? $patientId);
        ChartAccess::authorize(Auth::user(), $patient, HealthTool::BirthsDeaths);

        $this->patientId = $patient->id;
        $this->recordId = $record?->id;
        $this->admissionId = $record ? null : ($admissionId ? Admission::where('patient_id', $patient->id)->findOrFail($admissionId)->id : null);
        $arrival = $record || ! $arrivalId ? null : EmergencyArrival::where('patient_id', $patient->id)->findOrFail($arrivalId);
        $this->arrivalId = $arrival?->id;
        $at = fn ($t) => $t?->timezone(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i') ?? '';
        $doctor = $arrival?->employee_id ?? ($this->admissionId ? Admission::find($this->admissionId)?->employee_id : null);
        $this->form = $record
            ? collect(BirthsDeaths::DEATH_LABELS)->keys()->reject(fn ($f) => $f === 'icd_label')
                ->mapWithKeys(fn ($f) => [$f => in_array($f, ['died_at', 'body_handed_at'], true) ? $at($record->{$f}) : (string) $record->{$f}])->all()
            : ['died_at' => $at($arrival?->outcome_at ?? now()), 'employee_id' => (string) ($doctor ?? '')];
        $this->reason = '';
        $this->icdSearch = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'death-form');
    }

    public function pickIcd(string $code): void
    {
        $this->form['icd_code'] = $code;
        $this->icdSearch = '';
    }

    public function save(): void
    {
        $patient = Patient::findOrFail($this->patientId);
        ChartAccess::authorize(Auth::user(), $patient, HealthTool::BirthsDeaths);

        try {
            if ($this->recordId) {
                $changed = BirthsDeaths::correctDeath(DeathRecord::findOrFail($this->recordId), $this->form, $this->reason, Auth::user());
                $message = $changed ? 'Death record updated. Earlier values are kept beside it.' : 'Nothing changed.';
            } else {
                $record = BirthsDeaths::death($patient, $this->form, $this->admissionId ? Admission::findOrFail($this->admissionId) : null,
                    $this->arrivalId ? EmergencyArrival::findOrFail($this->arrivalId) : null, Auth::user());
                $message = 'On the death register as '.$record->record_no.'.'.($this->admissionId ? ' The desk discharges the admission as expired.' : '');
            }
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, ['death', 'reason'], true) ? $k : 'form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'death-form');
        $this->dispatch('register-saved');
        $this->toastSuccess($message);
    }

    public function with(): array
    {
        return [
            'patient' => $this->patientId ? Patient::find($this->patientId, ['id', 'name', 'mr_no']) : null,
            'record' => $this->recordId ? DeathRecord::find($this->recordId, ['id', 'record_no']) : null,
            'doctors' => $this->patientId ? Doctor::query()->with('employee:id,name')->where('is_active', true)->get() : collect(),
            'icdMatches' => mb_strlen(trim($this->icdSearch)) >= 2 ? Icd10::search($this->icdSearch, 6) : [],
            'icdLabel' => Icd10::label(Icd10::normalize($this->form['icd_code'] ?? null)),
        ];
    }
}; ?>

<div>
    <x-ui.modal name="death-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-death-form>
            <h2 class="text-lg font-bold text-ink">{{ $record ? $record->record_no : 'A death' }} · {{ $patient?->name }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Died at" name="form.died_at" for="dAt"><x-ui.input type="datetime-local" wire:model="form.died_at" id="dAt" /></x-ui.field>
                <x-ui.field label="Certifying doctor" name="form.employee_id" for="dDoctor">
                    <div wire:key="sel-form.employee_id-{{ $form['employee_id'] ?? '' }}">
                        <x-ui.select wire:model="form.employee_id" id="dDoctor">
                            <option value="">Choose</option>
                            @foreach ($doctors as $d)
                                <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <x-ui.field label="Cause of death" name="form.cause" for="dCause" help="Kept encrypted.">
                <textarea wire:model="form.cause" id="dCause" rows="2"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field label="ICD-10 code" name="form.icd_code" for="dIcd"><x-ui.input wire:model.live.debounce.500ms="form.icd_code" id="dIcd" placeholder="I21.9" /></x-ui.field>
                <div class="sm:col-span-2">
                    <x-ui.field label="Find a code" for="dIcdSearch"><x-ui.input wire:model.live.debounce.300ms="icdSearch" id="dIcdSearch" placeholder="heart attack, sepsis…" /></x-ui.field>
                    @foreach ($icdMatches as $code => $name)
                        <button type="button" wire:click="pickIcd('{{ $code }}')"
                            class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-surface-sunken"><strong>{{ $code }}</strong> {{ $name }}</button>
                    @endforeach
                    @if ($icdLabel)
                        <p class="mt-1 text-xs text-ink-muted">{{ $icdLabel }}</p>
                    @endif
                </div>
            </div>
            <div class="grid gap-3 border-t border-line pt-4 sm:grid-cols-2">
                <x-ui.field label="Next of kin" name="form.next_of_kin" for="dKin"><x-ui.input wire:model="form.next_of_kin" id="dKin" /></x-ui.field>
                <x-ui.field label="Relation" name="form.kin_relation" for="dRel"><x-ui.input wire:model="form.kin_relation" id="dRel" placeholder="Son, wife…" /></x-ui.field>
                <x-ui.field label="Kin's phone" name="form.kin_phone" for="dPhone"><x-ui.input wire:model="form.kin_phone" id="dPhone" /></x-ui.field>
                <x-ui.field label="Kin's CNIC" name="form.kin_cnic" for="dCnic"><x-ui.input wire:model="form.kin_cnic" id="dCnic" placeholder="35202-1234567-1" /></x-ui.field>
                <x-ui.field label="Body handed to" name="form.body_handed_to" for="dTo"><x-ui.input wire:model="form.body_handed_to" id="dTo" /></x-ui.field>
                <x-ui.field label="Handed over at" name="form.body_handed_at" for="dHanded"><x-ui.input type="datetime-local" wire:model="form.body_handed_at" id="dHanded" /></x-ui.field>
            </div>
            @if ($record)
                <x-ui.field label="Why are you changing it?" name="reason" for="dReason" help="Needed only to change something already written.">
                    <x-ui.input wire:model="reason" id="dReason" />
                </x-ui.field>
            @endif
            <x-ui.error :messages="$errors->get('death')" />
            <div class="flex justify-end"><x-ui.button type="submit">{{ $record ? 'Save' : 'Put on the death register' }}</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
