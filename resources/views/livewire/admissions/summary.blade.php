<?php

use App\Actions\AdmissionSummaries;
use App\Actions\ClinicalRecords;
use App\Actions\LabOrders;
use App\Enums\AccessAction;
use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\LabOrder;
use App\Models\LabTest;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * An admission's clinical part, inside the admission screen: the reason for
 * admission, tests ordered during the stay, and the discharge summary,
 * written by the doctor, signed, then amended only. Clinical staff only;
 * opening it is logged.
 */
new class extends Component
{
    use Toasts;

    public const LABELS = ['final_diagnosis' => 'Final diagnosis', 'course' => 'Course in hospital', 'procedures_done' => 'Procedures done',
        'discharge_medication' => 'Medicines on discharge', 'discharge_advice' => 'Advice', 'follow_up_on' => 'Follow-up on'];

    #[Locked]
    public int $admissionId;

    /** @var array<string, string> */
    public array $form = [];

    public string $labTestId = '';
    public string $amendField = 'final_diagnosis';
    public string $amendValue = '';
    public string $amendReason = '';

    public function mount(int $admissionId): void
    {
        $admission = Admission::with('patient')->findOrFail($admissionId);
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::HealthClinical) && PatientScope::allows(Auth::user(), $admission->patient), 403);
        $this->admissionId = $admission->id;
        $this->fillForm($admission);
        AuditTrail::record($admission, AccessAction::Viewed);
    }

    public function save(): void
    {
        AdmissionSummaries::save($this->admission(), $this->form, Auth::user());
        $this->toastSuccess('Summary saved.');
    }

    public function sign(): void
    {
        try {
            AdmissionSummaries::save($this->admission(), $this->form, Auth::user());
            AdmissionSummaries::sign($this->admission(), Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Summary signed. Print it for the patient.');
    }

    public function openAmend(string $field): void
    {
        abort_unless(array_key_exists($field, self::LABELS), 404);
        $this->amendField = $field;
        $this->amendValue = $this->form[$field] ?? '';
        $this->amendReason = '';
        $this->dispatch('open-modal', name: 'summary-amend');
    }

    public function amend(): void
    {
        try {
            ClinicalRecords::amend($this->admission(), $this->amendField, trim($this->amendValue), $this->amendReason, Auth::user(), null, self::LABELS[$this->amendField]);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->fillForm($this->admission());
        $this->dispatch('close-modal', name: 'summary-amend');
        $this->toastSuccess('Amended. The original is kept beside it.');
    }

    public function orderTest(): void
    {
        $this->validate(['labTestId' => ['required']]);
        $admission = $this->admission();
        LabOrders::order($admission->patient, LabTest::findOrFail((int) $this->labTestId), null, $admission, $admission->employee_id, Auth::user());
        $this->labTestId = '';
        $this->toastSuccess('Test ordered and added to the bill.');
    }

    protected function admission(): Admission
    {
        return Admission::with('patient')->findOrFail($this->admissionId);
    }

    protected function fillForm(Admission $admission): void
    {
        $this->form = collect(Admission::SUMMARY_FIELDS)->mapWithKeys(fn ($f) => [$f => $f === 'follow_up_on' ? (string) $admission->follow_up_on?->toDateString() : (string) $admission->{$f}])->all();
    }

    public function with(): array
    {
        $admission = $this->admission();
        $labOn = Auth::user()->shop->usesTool(HealthTool::LabOrders);

        return [
            'admission' => $admission,
            'labels' => self::LABELS,
            'amendments' => ClinicalRecords::amendments($admission),
            'labOn' => $labOn,
            'labTests' => $labOn && $admission->isOpen() ? LabTest::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'labOrders' => $labOn ? LabOrder::query()->where('admission_id', $admission->id)->latest('id')->get() : collect(),
        ];
    }
}; ?>

<div class="space-y-4" data-admission-clinical>
    <x-ui.card class="p-5 text-sm">
        <h3 class="mb-2 font-semibold text-ink">Reason for admission</h3>
        <p class="whitespace-pre-line">{{ $admission->reason ?: '—' }}</p>
        @if ($admission->icd_code)<p class="mt-1 text-ink-muted">{{ $admission->icd_code }}{{ $admission->icd_label ? ' · '.$admission->icd_label : '' }}</p>@endif
    </x-ui.card>

    @if ($labOn)
        <x-ui.card class="p-5">
            <h3 class="mb-2 text-sm font-semibold text-ink">Tests during the stay</h3>
            @foreach ($labOrders as $order)
                <a href="{{ route('lab.show', $order) }}" class="flex justify-between py-1 text-sm hover:text-link" wire:navigate wire:key="lo-{{ $order->id }}"><span>{{ $order->test_name }}</span><span class="text-ink-faint">{{ $order->status->label() }}</span></a>
            @endforeach
            @if ($admission->isOpen())
                <form wire:submit="orderTest" class="mt-2 flex gap-2">
                    <x-ui.select wire:model="labTestId" aria-label="Test">
                        <option value="">Order a test…</option>
                        @foreach ($labTests as $test)
                            <option value="{{ $test->id }}">{{ $test->name }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.button size="sm" type="submit">Order</x-ui.button>
                </form>
            @endif
        </x-ui.card>
    @endif

    <x-ui.card class="p-5" data-discharge-summary>
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-ink">Discharge summary</h3>
            <a href="{{ route('health.print', ['kind' => 'discharge', 'id' => $admission->id]) }}" target="_blank" class="text-sm text-link hover:underline">Print</a>
        </div>
        @if ($admission->summarySigned())
            <p class="mb-2 text-xs text-ink-faint">Signed {{ $admission->summary_signed_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</p>
            @foreach ($labels as $field => $label)
                <div class="mb-2 flex items-start justify-between gap-3 text-sm">
                    <div><p class="text-xs text-ink-faint">{{ $label }}</p><p class="whitespace-pre-line">{{ ($field === 'follow_up_on' ? $admission->follow_up_on?->format('d M Y') : $admission->{$field}) ?: '—' }}</p></div>
                    <x-ui.button size="sm" variant="ghost" wire:click="openAmend('{{ $field }}')">Amend</x-ui.button>
                </div>
            @endforeach
            @foreach ($amendments as $a)
                <p class="mt-1 rounded bg-surface-sunken/60 p-2 text-xs">{{ $a->field }} · {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} · {{ $a->user?->name }}: was “{{ $a->before ?? 'blank' }}”. {{ $a->reason }}</p>
            @endforeach
        @else
            <form wire:submit="save" class="space-y-3">
                @foreach ($labels as $field => $label)
                    <x-ui.field :label="$label" name="form.{{ $field }}" for="sum-{{ $field }}">
                        @if ($field === 'follow_up_on')
                            <x-ui.input type="date" wire:model="form.{{ $field }}" id="sum-{{ $field }}" class="w-48" />
                        @else
                            <textarea wire:model="form.{{ $field }}" id="sum-{{ $field }}" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
                        @endif
                    </x-ui.field>
                @endforeach
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" type="submit">Save</x-ui.button>
                    <x-ui.button type="button" wire:click="sign" wire:confirm="Sign the discharge summary? After that, changes are amendments.">Sign</x-ui.button>
                </div>
            </form>
        @endif
    </x-ui.card>

    <x-ui.modal name="summary-amend">
        <form wire:submit="amend" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Amend {{ strtolower($labels[$amendField] ?? '') }}</h2>
            <textarea wire:model="amendValue" rows="4" aria-label="Corrected" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            <x-ui.field label="Why" name="amendReason" for="sumAmendReason"><x-ui.input wire:model="amendReason" id="sumAmendReason" required /></x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Amend</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
