<?php

use App\Actions\ClinicalRecords;
use App\Actions\LabOrders;
use App\Enums\AccessAction;
use App\Enums\LabKind;
use App\Enums\LabOrderStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\LabOrder;
use App\Models\LabOrderResult;
use App\Models\Patient;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * One test: results entered per parameter against the range it was
 * ordered with (flagged high or low), a comment or radiology report, an
 * outside lab's PDF or a scan attached, then reported (signed). A reported
 * value is corrected by amendment, with the original kept.
 */
new #[Layout('layouts.app')] #[Title('Lab test')] class extends Component
{
    use Toasts, WithFileUploads;

    public const ATTACHMENT_KB = 10240;

    #[Locked]
    public int $orderId;

    /** @var array<int, string> result id => value */
    public array $values = [];

    public string $note = '';
    public $attachment = null;
    public string $outsourcedTo = '';

    public ?int $amendId = null;
    public string $amendValue = '';
    public string $amendReason = '';

    public function mount(LabOrder $order): void
    {
        abort_unless(PatientScope::allows(Auth::user(), Patient::findOrFail($order->patient_id)), 404);
        $this->orderId = $order->id;
        $this->load($order);
        AuditTrail::record($order, AccessAction::Viewed);
    }

    public function start(): void
    {
        $this->act(fn () => LabOrders::start($this->order()), 'Started.');
    }

    public function save(): void
    {
        $this->act(fn () => LabOrders::enter($this->order(), $this->values, $this->note, Auth::user()), 'Results saved.');
        $this->load($this->order());
    }

    public function upload(): void
    {
        $this->validate(['attachment' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.self::ATTACHMENT_KB]]);
        $this->act(fn () => LabOrders::attach($this->order(), $this->attachment, $this->outsourcedTo, Auth::user()), 'Report attached.');
        $this->attachment = null;
    }

    public function sign(): void
    {
        LabOrders::enter($this->order(), $this->values, $this->note, Auth::user());
        $this->act(fn () => LabOrders::sign($this->order(), Auth::user()), 'Reported. Corrections from now on are amendments.');
    }

    public function cancel(): void
    {
        $this->act(fn () => LabOrders::cancel($this->order(), Auth::user()), 'Cancelled.');
    }

    public function openAmend(int $resultId): void
    {
        $result = LabOrderResult::where('lab_order_id', $this->orderId)->findOrFail($resultId);
        $this->amendId = $result->id;
        $this->amendValue = (string) $result->value;
        $this->amendReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'lab-amend');
    }

    public function amend(): void
    {
        try {
            LabOrders::amendResult($this->order(), LabOrderResult::findOrFail($this->amendId), $this->amendValue, $this->amendReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [['reason' => 'amendReason', 'value' => 'amendValue'][$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'lab-amend');
        $this->toastSuccess('Amended. The original is kept beside it.');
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

    protected function order(): LabOrder
    {
        return LabOrder::with('results', 'patient')->findOrFail($this->orderId);
    }

    protected function load(LabOrder $order): void
    {
        $this->values = $order->results->mapWithKeys(fn ($r) => [$r->id => (string) $r->value])->all();
        $this->note = (string) $order->result_note;
        $this->outsourcedTo = (string) $order->outsourced_to;
    }

    public function with(): array
    {
        $order = $this->order();

        return ['order' => $order, 'patient' => $order->patient, 'amendments' => ClinicalRecords::amendments($order)];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$order->number().' · '.$patient->name.' · '.$patient->mr_no.($patient->ageSexLabel() ? ' · '.$patient->ageSexLabel() : '')">
            {{ $order->test_name }}
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('lab.index') }}" wire:navigate>Worklist</x-ui.button>
                @if ($order->isSigned())
                    <x-ui.button href="{{ route('health.print', ['kind' => 'lab', 'id' => $order->id]) }}" target="_blank">Print report</x-ui.button>
                @endif
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    <p class="mb-4"><x-ui.badge>{{ $order->status->label() }}</x-ui.badge>
        @if ($order->status === LabOrderStatus::Ordered)
            <x-ui.button size="sm" variant="secondary" wire:click="start">Start</x-ui.button>
        @endif
    </p>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card class="min-w-0 p-5 lg:col-span-2">
            @if ($order->results->isNotEmpty())
                <x-ui.table :headers="['Test', 'Result', 'Unit', 'Range', '']" data-results>
                    @foreach ($order->results as $result)
                        <tr wire:key="r-{{ $result->id }}">
                            <td class="px-3 py-2 text-sm">{{ $result->name }}</td>
                            <td class="px-3 py-2 text-sm">
                                @if ($order->isSigned())
                                    <span @class(['font-semibold text-danger' => $result->flag?->isOut()])>{{ $result->value ?? '—' }} {{ $result->flag?->isOut() ? $result->flag->label() : '' }}</span>
                                @else
                                    <x-ui.input wire:model="values.{{ $result->id }}" class="w-28" aria-label="{{ $result->name }}" />
                                @endif
                            </td>
                            <td class="px-3 py-2 text-sm text-ink-muted">{{ $result->unit }}</td>
                            <td class="px-3 py-2 text-sm text-ink-muted">{{ $result->rangeLabel() ?: '—' }}</td>
                            <td class="px-3 py-2 text-right">@if ($order->isSigned())<x-ui.button size="sm" variant="ghost" wire:click="openAmend({{ $result->id }})">Amend</x-ui.button>@endif</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif

            @if ($order->isSigned())
                @if ($order->result_note)<p class="mt-4 whitespace-pre-line text-sm">{{ $order->result_note }}</p>@endif
            @else
                <x-ui.field label="{{ $order->kind === LabKind::Radiology ? 'Report' : 'Comments' }}" name="note" for="note" class="mt-4">
                    <textarea wire:model="note" id="note" rows="4" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
                </x-ui.field>
                <div class="mt-4 flex flex-wrap justify-end gap-2">
                    @if ($order->sale_id === null)
                        <x-ui.button variant="ghost" wire:click="cancel" wire:confirm="Cancel this test?">Cancel test</x-ui.button>
                    @endif
                    <x-ui.button variant="secondary" wire:click="save">Save</x-ui.button>
                    <x-ui.button wire:click="sign" wire:confirm="Report this result? After that, corrections are amendments." data-sign-lab>Report &amp; sign</x-ui.button>
                </div>
            @endif

            @if ($amendments->isNotEmpty())
                <div class="mt-4 border-t border-line pt-3 text-xs" data-amendments>
                    @foreach ($amendments as $a)
                        <p class="mb-1"><strong>{{ $a->field }}</strong> was {{ $a->before ?? 'blank' }}, now {{ $a->after ?? 'blank' }} · {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} · {{ $a->user?->name }} · {{ $a->reason }}</p>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card class="min-w-0 p-5">
            <h3 class="mb-2 text-sm font-semibold text-ink">Outside report or scan</h3>
            @if ($order->attachment_path)
                <a href="{{ route('lab.attachment', $order) }}" target="_blank" class="text-sm text-link hover:underline">{{ $order->attachment_name }}</a>
                @if ($order->outsourced_to)<p class="text-xs text-ink-faint">From {{ $order->outsourced_to }}</p>@endif
            @endif
            @unless ($order->isSigned())
                <form wire:submit="upload" class="mt-3 space-y-2">
                    <x-ui.input wire:model="outsourcedTo" placeholder="Lab it was sent to (optional)" aria-label="Outside lab" />
                    <x-ui.file-input wire:model="attachment" accept="application/pdf,image/*" />
                    <x-ui.error :messages="$errors->get('attachment')" />
                    <x-ui.button size="sm" type="submit">Attach</x-ui.button>
                </form>
            @endunless
        </x-ui.card>
    </div>

    <x-ui.modal name="lab-amend" max-width="md">
        <form wire:submit="amend" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Amend a result</h2>
            <x-ui.field label="Corrected value" name="amendValue" for="labAmendValue"><x-ui.input wire:model="amendValue" id="labAmendValue" /></x-ui.field>
            <x-ui.field label="Why" name="amendReason" for="labAmendReason"><x-ui.input wire:model="amendReason" id="labAmendReason" required /></x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Amend</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
