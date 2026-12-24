<?php

use App\Actions\BirthsDeaths;
use App\Enums\BirthOutcome;
use App\Enums\DeliveryMethod;
use App\Enums\Gender;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\BirthRecord;
use App\Models\Doctor;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/**
 * A birth on the register, against the mother's admission (one per baby),
 * or a correction to one: changing what was written takes a reason.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public ?int $admissionId = null;
    #[Locked]
    public ?int $recordId = null;

    /** @var array<string, string> */
    public array $form = [];

    public string $reason = '';

    #[On('open-birth-form')]
    public function open(?int $admissionId = null, ?int $recordId = null): void
    {
        $record = $recordId ? BirthRecord::findOrFail($recordId) : null;
        $admission = Admission::with('patient')->findOrFail($record?->admission_id ?? $admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::BirthsDeaths);

        $this->admissionId = $admission->id;
        $this->recordId = $record?->id;
        $this->form = $record
            ? collect(BirthsDeaths::BIRTH_LABELS)->keys()->mapWithKeys(fn ($f) => [$f => match ($f) {
                'born_at' => $record->born_at->timezone(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i'),
                'gender', 'delivery', 'outcome' => (string) $record->{$f}?->value,
                default => (string) $record->{$f},
            }])->all()
            : ['born_at' => now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i'), 'gender' => '', 'delivery' => DeliveryMethod::Normal->value,
                'outcome' => BirthOutcome::LiveBirth->value, 'employee_id' => (string) ($admission->employee_id ?? '')];
        $this->reason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'birth-form');
    }

    public function save(): void
    {
        $admission = Admission::with('patient')->findOrFail($this->admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::BirthsDeaths);

        try {
            if ($this->recordId) {
                $changed = BirthsDeaths::correctBirth(BirthRecord::findOrFail($this->recordId), $this->form, $this->reason, Auth::user());
                $message = $changed ? 'Birth record updated. Earlier values are kept beside it.' : 'Nothing changed.';
            } else {
                $message = 'On the birth register as '.BirthsDeaths::birth($admission, $this->form, Auth::user())->record_no.'. Print the birth slip for the family.';
            }
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'reason' ? $k : 'form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'birth-form');
        $this->dispatch('register-saved');
        $this->toastSuccess($message);
    }

    public function with(): array
    {
        return [
            'mother' => $this->admissionId ? Admission::with('patient:id,name')->find($this->admissionId)?->patient : null,
            'record' => $this->recordId ? BirthRecord::find($this->recordId, ['id', 'record_no']) : null,
            'doctors' => $this->admissionId ? Doctor::query()->with('employee:id,name')->where('is_active', true)->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-ui.modal name="birth-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-birth-form>
            <h2 class="text-lg font-bold text-ink">{{ $record ? $record->record_no : 'A birth' }} · mother {{ $mother?->name }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Born at" name="form.born_at" for="bAt"><x-ui.input type="datetime-local" wire:model="form.born_at" id="bAt" /></x-ui.field>
                <x-ui.field label="Sex" name="form.gender" for="bSex">
                    <div wire:key="sel-form.gender-{{ $form['gender'] ?? '' }}">
                        <x-ui.select wire:model="form.gender" id="bSex">
                            <option value="">Not recorded</option>
                            @foreach (Gender::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Delivery" name="form.delivery" for="bDelivery">
                    <div wire:key="sel-form.delivery-{{ $form['delivery'] ?? '' }}">
                        <x-ui.select wire:model="form.delivery" id="bDelivery">
                            @foreach (DeliveryMethod::cases() as $d)
                                <option value="{{ $d->value }}">{{ $d->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Outcome" name="form.outcome" for="bOutcome">
                    <div wire:key="sel-form.outcome-{{ $form['outcome'] ?? '' }}">
                        <x-ui.select wire:model="form.outcome" id="bOutcome">
                            @foreach (BirthOutcome::cases() as $o)
                                <option value="{{ $o->value }}">{{ $o->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Weight (grams)" name="form.weight_grams" for="bWeight"><x-ui.input type="number" min="300" max="7000" wire:model="form.weight_grams" id="bWeight" /></x-ui.field>
                <x-ui.field label="Father's name" name="form.father_name" for="bFather"><x-ui.input wire:model="form.father_name" id="bFather" /></x-ui.field>
                <x-ui.field label="Doctor" name="form.employee_id" for="bDoctor" class="sm:col-span-2">
                    <div wire:key="sel-form.employee_id-{{ $form['employee_id'] ?? '' }}">
                        <x-ui.select wire:model="form.employee_id" id="bDoctor">
                            <option value="">Not recorded</option>
                            @foreach ($doctors as $d)
                                <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <x-ui.field label="Notes" name="form.notes" for="bNotes" help="Kept encrypted.">
                <textarea wire:model="form.notes" id="bNotes" rows="2"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            @if ($record)
                <x-ui.field label="Why are you changing it?" name="reason" for="bReason"><x-ui.input wire:model="reason" id="bReason" /></x-ui.field>
            @endif
            <div class="flex justify-end"><x-ui.button type="submit">{{ $record ? 'Save' : 'Put on the birth register' }}</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
