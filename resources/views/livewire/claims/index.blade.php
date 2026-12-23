<?php

use App\Actions\HealthClaims;
use App\Actions\Patients;
use App\Enums\ClaimDocument;
use App\Enums\ClaimStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\HealthClaim;
use App\Models\HealthPayer;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Panel and insurance claims, tracked only: which insurer, TPA, company
 * panel or Sehat Card, for which visit or admission, the papers still
 * missing, and where each claim stands. The money is received on the payer
 * account with Receive Payment, like any other.
 */
new #[Layout('layouts.app')] #[Title('Panel Claims')] class extends Component
{
    use Toasts;

    #[Url(except: 'pending')]
    public string $status = 'pending';

    public string $patientSearch = '';
    public ?int $patientId = null;
    public string $payerId = '';
    public string $record = '';
    public string $amount = '';
    public string $memberNo = '';
    /** @var list<string> */
    public array $documents = [];

    public ?int $movingId = null;
    public string $moveTo = '';
    public string $moveAmount = '';
    public string $moveNotes = '';

    public function openCreate(): void
    {
        $this->reset(['patientSearch', 'patientId', 'payerId', 'record', 'amount', 'memberNo', 'documents']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'claim-form');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function create(): void
    {
        $this->validate(['patientId' => ['required'], 'payerId' => ['required'], 'amount' => ['required', 'numeric', 'min:0']],
            ['patientId.required' => 'Choose the patient.', 'payerId.required' => 'Choose who the claim is on.']);
        [$kind, $id] = array_pad(explode(':', $this->record), 2, null);

        try {
            HealthClaims::open(Patient::findOrFail($this->patientId), HealthPayer::findOrFail((int) $this->payerId),
                $kind === 'visit' ? Visit::findOrFail((int) $id) : null, $kind === 'admission' ? Admission::findOrFail((int) $id) : null,
                (float) $this->amount, $this->memberNo, $this->documents, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'claim-form');
        $this->toastSuccess('Claim opened as a draft.');
    }

    public function openMove(int $id, string $to): void
    {
        $claim = HealthClaim::findOrFail($id);
        $this->movingId = $claim->id;
        $this->moveTo = ClaimStatus::from($to)->value;
        $this->moveAmount = $to === ClaimStatus::Paid->value ? (string) (float) $claim->amount_approved : (string) (float) $claim->amount_claimed;
        $this->moveNotes = '';
        $this->dispatch('open-modal', name: 'claim-move');
    }

    public function move(): void
    {
        $this->validate(['moveAmount' => ['nullable', 'numeric', 'min:0']]);

        try {
            HealthClaims::move(HealthClaim::findOrFail($this->movingId), ClaimStatus::from($this->moveTo), $this->moveAmount === '' ? null : (float) $this->moveAmount, $this->moveNotes);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'claim-move');
        $this->toastSuccess('Claim updated.');
    }

    public function toggleDocument(int $id, string $document): void
    {
        $claim = HealthClaim::findOrFail($id);
        $ready = $claim->documents ?? [];
        HealthClaims::setDocuments($claim, in_array($document, $ready, true) ? array_values(array_diff($ready, [$document])) : [...$ready, ClaimDocument::from($document)->value]);
    }

    public function with(): array
    {
        $patient = $this->patientId ? Patient::find($this->patientId) : null;

        return [
            'claims' => HealthClaim::query()->with('payer:id,name', 'patient:id,name,mr_no')
                ->when($this->status === 'pending', fn ($q) => $q->whereIn('status', [ClaimStatus::Draft->value, ClaimStatus::Submitted->value, ClaimStatus::Approved->value]))
                ->when($this->status === 'closed', fn ($q) => $q->whereIn('status', [ClaimStatus::Paid->value, ClaimStatus::Rejected->value]))
                ->latest('id')->limit(100)->get(),
            'payers' => HealthPayer::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'chosenPatient' => $patient,
            'records' => $patient ? collect()
                ->concat(Visit::query()->where('patient_id', $patient->id)->latest('visited_at')->limit(10)->get(['id', 'visited_at'])->map(fn ($v) => ['visit:'.$v->id, 'Visit '.$v->visited_at->timezone('Asia/Karachi')->format('d M Y')]))
                ->concat(Admission::query()->where('patient_id', $patient->id)->latest('admitted_at')->limit(5)->get(['id', 'admission_no'])->map(fn ($a) => ['admission:'.$a->id, $a->admission_no]))
                : collect(),
            'patientMatches' => mb_strlen($this->patientSearch) >= 2 ? Patients::search(Auth::user()->shop_id, $this->patientSearch)->orderBy('name')->limit(8)->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Insurers, TPAs, company panels and Sehat Card: tracked here, filed with them">Panel Claims</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.segmented wire:model.live="status" name="status" label="Status" :options="['pending' => 'Open', 'closed' => 'Paid or rejected', 'all' => 'All']" class="w-80" />
        <x-ui.button class="ml-auto" wire:click="openCreate" data-new-claim>New claim</x-ui.button>
    </div>

    @if ($payers->isEmpty())
        <x-ui.alert variant="info" class="mb-4">Add your panels and insurers in Health Setup first.</x-ui.alert>
    @endif

    @if ($claims->isEmpty())
        <x-ui.empty-state title="No claims here" />
    @else
        <div class="space-y-3" data-claims>
            @foreach ($claims as $claim)
                <x-ui.card class="p-4" wire:key="c-{{ $claim->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3 text-sm">
                        <div>
                            <p class="font-semibold">{{ $claim->number() }} · {{ $claim->payer?->name }} <x-ui.badge>{{ $claim->status->label() }}</x-ui.badge></p>
                            <p class="text-ink-muted">{{ $claim->patient?->name }} · {{ $claim->patient?->mr_no }}{{ $claim->member_no ? ' · member '.$claim->member_no : '' }}</p>
                            <p>Claimed Rs {{ number_format((float) $claim->amount_claimed, 2) }}{{ $claim->amount_approved !== null ? ' · approved Rs '.number_format((float) $claim->amount_approved, 2) : '' }}{{ $claim->amount_paid !== null ? ' · paid Rs '.number_format((float) $claim->amount_paid, 2) : '' }}</p>
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach (ClaimDocument::cases() as $doc)
                                    <label class="inline-flex items-center gap-1 text-xs"><input type="checkbox" @checked(in_array($doc->value, $claim->documents ?? [], true)) wire:click="toggleDocument({{ $claim->id }}, '{{ $doc->value }}')" class="rounded border-line-strong">{{ $doc->label() }}</label>
                                @endforeach
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1">
                            @foreach (match ($claim->status) { ClaimStatus::Draft, ClaimStatus::Rejected => [ClaimStatus::Submitted], ClaimStatus::Submitted => [ClaimStatus::Approved, ClaimStatus::Rejected], ClaimStatus::Approved => [ClaimStatus::Paid, ClaimStatus::Rejected], default => [] } as $to)
                                <x-ui.button size="sm" variant="secondary" wire:click="openMove({{ $claim->id }}, '{{ $to->value }}')">{{ $to->label() }}</x-ui.button>
                            @endforeach
                        </div>
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="claim-form" max-width="lg">
        <form wire:submit="create" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">New claim</h2>
            @if ($chosenPatient)
                <p class="text-sm">For <strong>{{ $chosenPatient->name }}</strong> · {{ $chosenPatient->mr_no }} <button type="button" class="text-link hover:underline" wire:click="$set('patientId', null)">change</button></p>
            @else
                <x-ui.field label="Patient" name="patientId" for="claimPatient"><x-ui.input wire:model.live.debounce.300ms="patientSearch" id="claimPatient" /></x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <x-ui.field label="Claim on" name="payerId" for="claimPayer">
                <x-ui.select wire:model="payerId" id="claimPayer">
                    <option value="">Choose</option>
                    @foreach ($payers as $p)
                        <option value="{{ $p->id }}">{{ $p->name }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if ($records->isNotEmpty())
                <x-ui.field label="For" name="record" for="claimRecord">
                    <x-ui.select wire:model="record" id="claimRecord">
                        <option value="">Not one visit or admission</option>
                        @foreach ($records as [$value, $label])
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            @endif
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Amount claimed" name="amount" for="claimAmount"><x-ui.input type="number" step="0.01" min="0" wire:model="amount" id="claimAmount" /></x-ui.field>
                <x-ui.field label="Member / card no." name="memberNo" for="memberNo"><x-ui.input wire:model="memberNo" id="memberNo" /></x-ui.field>
            </div>
            <x-ui.field label="Papers ready" name="documents" for="docs">
                <div class="flex flex-wrap gap-3">
                    @foreach (ClaimDocument::cases() as $doc)
                        <label class="inline-flex items-center gap-1 text-sm"><input type="checkbox" wire:model="documents" value="{{ $doc->value }}" class="rounded border-line-strong">{{ $doc->label() }}</label>
                    @endforeach
                </div>
            </x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Open claim</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="claim-move" max-width="md">
        <form wire:submit="move" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Mark {{ $moveTo ? strtolower(ClaimStatus::from($moveTo)->label()) : '' }}</h2>
            @if (in_array($moveTo, [ClaimStatus::Approved->value, ClaimStatus::Paid->value], true))
                <x-ui.field label="{{ $moveTo === ClaimStatus::Paid->value ? 'Amount received' : 'Amount approved' }}" name="moveAmount" for="moveAmount"><x-ui.input type="number" step="0.01" min="0" wire:model="moveAmount" id="moveAmount" /></x-ui.field>
            @endif
            @if ($moveTo === ClaimStatus::Paid->value)
                <p class="text-sm text-ink-muted">Receive the money on the payer's account too (Receive Payment), so their dues come down.</p>
            @endif
            <x-ui.field label="Note" name="moveNotes" for="moveNotes"><x-ui.input wire:model="moveNotes" id="moveNotes" /></x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
