<?php

use App\Actions\BloodBank;
use App\Actions\BloodStock;
use App\Enums\AccessAction;
use App\Enums\BloodGroup;
use App\Enums\BloodRequestUrgency;
use App\Enums\CrossmatchResult;
use App\Enums\ReactionSeverity;
use App\Enums\TransfusionReactionKind;
use App\Livewire\Concerns\Toasts;
use App\Models\BloodIssue;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\Doctor;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One blood request at the bank: the patient's grouping, the units that
 * suit them (cross-matched red cells held for them first), the cross-matches
 * done, and each unit signed out, with its transfusion times, a return, and
 * any reaction. Every opening is in the patient's access log.
 */
new #[Layout('layouts.app')] #[Title('Blood Request')] class extends Component
{
    use Toasts;

    #[Locked]
    public int $requestId;

    public string $group = '';

    public ?int $unitId = null;
    public string $matchResult = 'compatible';
    public string $matchMethod = '';
    public string $receivedBy = '';
    public string $releasedBy = '';

    public ?int $issueId = null;
    public string $returnReason = '';
    public string $startedAt = '';
    public string $endedAt = '';
    /** @var array<string, string> */
    public array $reaction = [];

    public function mount(BloodRequest $bloodRequest): void
    {
        abort_unless(PatientScope::allows(Auth::user(), $bloodRequest->patient), 404);
        $this->requestId = $bloodRequest->id;
        $this->group = (string) $bloodRequest->patient_group?->value;
        AuditTrail::record($bloodRequest, AccessAction::Viewed, null, Auth::user());
    }

    public function saveGroup(): void
    {
        $group = BloodGroup::tryFrom($this->group);

        if ($group === null) {
            $this->addError('group', 'Choose the group.');

            return;
        }

        $this->attempt(fn () => BloodBank::groupPatient($this->request(), $group, Auth::user()), 'Grouped.');
    }

    public function openUnit(int $id, string $modal): void
    {
        $this->unitId = BloodUnit::findOrFail($id)->id;
        $this->matchResult = CrossmatchResult::Compatible->value;
        $this->matchMethod = '';
        $this->receivedBy = '';
        $this->releasedBy = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal);
    }

    public function crossmatch(): void
    {
        $this->attempt(fn () => BloodBank::crossmatch($this->request(), BloodUnit::findOrFail($this->unitId), CrossmatchResult::from($this->matchResult),
            $this->matchMethod, Auth::user()), 'Cross-match recorded.', 'bb-match');
    }

    public function issue(): void
    {
        $this->attempt(fn () => BloodBank::issue($this->request(), BloodUnit::findOrFail($this->unitId), $this->receivedBy, Auth::user(),
            $this->releasedBy !== '' ? (int) $this->releasedBy : null), 'Signed out.', 'bb-issue');
    }

    public function openIssue(int $id, string $modal): void
    {
        $issue = $this->issueFor($id);
        $this->issueId = $issue->id;
        $this->returnReason = '';
        $now = now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i');
        $this->startedAt = $issue->transfusion_started_at?->timezone(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i') ?? $now;
        $this->endedAt = $issue->transfusion_ended_at?->timezone(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i') ?? ($issue->transfusion_started_at ? $now : '');
        $this->reaction = ['noticed_at' => $now, 'kind' => TransfusionReactionKind::Febrile->value, 'severity' => ReactionSeverity::Mild->value, 'details' => '',
            'action_taken' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal);
    }

    public function returnUnit(): void
    {
        $this->attempt(fn () => BloodBank::returnUnit($this->issueFor((int) $this->issueId), $this->returnReason, Auth::user()), 'Back at the bank.', 'bb-return');
    }

    public function saveTransfusion(): void
    {
        $this->attempt(fn () => BloodBank::transfusion($this->issueFor((int) $this->issueId), $this->startedAt, $this->endedAt, Auth::user()), 'Saved.', 'bb-transfusion');
    }

    public function saveReaction(): void
    {
        try {
            BloodBank::reportReaction($this->issueFor((int) $this->issueId), $this->reaction, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['reaction.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-reaction');
        $this->toastSuccess('Reaction reported.');
    }

    public function close(): void
    {
        $this->attempt(fn () => BloodBank::cancel($this->request(), Auth::user()), 'Request closed.');
    }

    protected function attempt(callable $action, string $message, ?string $modal = null): void
    {
        $this->resetErrorBag();

        try {
            $action();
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

    protected function request(): BloodRequest
    {
        $request = BloodRequest::with('patient')->findOrFail($this->requestId);
        abort_unless(PatientScope::allows(Auth::user(), $request->patient), 404);

        return $request;
    }

    protected function issueFor(int $id): BloodIssue
    {
        return BloodIssue::query()->where('blood_request_id', $this->request()->id)->findOrFail($id);
    }

    public function with(): array
    {
        $request = $this->request()->load('employee:id,name', 'admission:id,admission_no');
        $issues = BloodIssue::query()->where('blood_request_id', $request->id)->with('unit', 'user:id,name', 'releasedBy:id,name', 'reactions')->orderBy('issued_at')->get();

        return [
            'request' => $request,
            'candidates' => $request->isOpen() ? BloodStock::candidates($request) : collect(),
            'matches' => $request->crossmatches()->with('unit:id,unit_no', 'user:id,name')->latest('done_at')->get(),
            'issues' => $issues,
            'issuedCount' => $issues->whereNull('returned_at')->count(),
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'unit' => $this->unitId ? BloodUnit::find($this->unitId) : null,
            'emergency' => $request->urgency === BloodRequestUrgency::Emergency,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="{{ $request->patient->name }} · {{ $request->patient->mr_no }}{{ $request->admission ? ' · '.$request->admission->admission_no : '' }}">
            {{ $request->request_no }}
        </x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="blood-bank" active="blood-bank.requests" />

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="min-w-0 space-y-4 lg:col-span-2">
            <x-ui.card class="p-5" data-request-summary>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="text-sm">
                        <p class="text-base font-semibold text-ink">{{ $request->units }} × {{ $request->component->label() }}</p>
                        <p class="text-ink-muted">Dr {{ $request->employee?->name }} · {{ $request->requested_at->timezone(DoseSchedule::TIMEZONE)->format('d M Y g:i A') }}</p>
                        @if (filled($request->indication))
                            <p class="mt-1">{{ $request->indication }}</p>
                        @endif
                        <p class="mt-1">{{ $issuedCount }} of {{ $request->units }} issued</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1">
                        <x-ui.badge :variant="$request->urgency->badge()">{{ $request->urgency->label() }}</x-ui.badge>
                        <x-ui.badge :variant="$request->status->badge()">{{ $request->status->label() }}</x-ui.badge>
                        @if ($request->isOpen())
                            <x-ui.button size="sm" variant="ghost" wire:click="close" confirm="Close this request? Units held for it go back on the shelf." confirm-label="Close" data-close-request>
                                Close request
                            </x-ui.button>
                        @endif
                    </div>
                </div>
            </x-ui.card>

            @if ($request->isOpen())
                <x-ui.card class="p-5">
                    <h3 class="mb-3 text-sm font-semibold text-ink">Units that suit {{ $request->patient_group ? 'a '.$request->patient_group->label().' patient' : 'an ungrouped patient' }}</h3>
                    @if (! $request->patient_group)
                        <x-ui.alert variant="warning" class="mb-3">
                            Group the patient first.{{ $emergency ? ' In an emergency, O-negative red cells or AB plasma can go before that, on a doctor\'s word.' : '' }}
                        </x-ui.alert>
                    @endif
                    @if ($candidates->isEmpty())
                        <p class="text-sm text-ink-muted">No suitable {{ mb_strtolower($request->component->label()) }} in date on the shelf.</p>
                    @else
                        <x-ui.table :headers="['Unit', 'Group', 'Expires', '']" stack data-candidates>
                            @foreach ($candidates as $u)
                                <x-ui.table-row wire:key="c-{{ $u->id }}">
                                    <x-ui.table-cell label="Unit" primary><span class="font-semibold">{{ $u->unit_no }}</span>
                                        @if ($u->reserved_request_id === $request->id)
                                            <x-ui.badge variant="info">Cross-matched</x-ui.badge>
                                        @endif
                                    </x-ui.table-cell>
                                    <x-ui.table-cell label="Group">{{ $u->blood_group->label() }}</x-ui.table-cell>
                                    <x-ui.table-cell label="Expires">{{ $u->expires_at->timezone(DoseSchedule::TIMEZONE)->format('d M Y') }}</x-ui.table-cell>
                                    <x-ui.table-cell label="" actions>
                                        @if ($request->component->isRedCells() && $u->reserved_request_id !== $request->id && $request->patient_group)
                                            <x-ui.button size="sm" variant="secondary" wire:click="openUnit({{ $u->id }}, 'bb-match')" data-crossmatch>Cross-match</x-ui.button>
                                        @endif
                                        @if (! $request->component->isRedCells() || $u->reserved_request_id === $request->id || $emergency)
                                            <x-ui.button size="sm" wire:click="openUnit({{ $u->id }}, 'bb-issue')" data-issue-unit>Issue</x-ui.button>
                                        @endif
                                    </x-ui.table-cell>
                                </x-ui.table-row>
                            @endforeach
                        </x-ui.table>
                    @endif
                </x-ui.card>
            @endif

            <x-ui.card class="p-5" data-issues>
                <h3 class="mb-3 text-sm font-semibold text-ink">Signed out</h3>
                @forelse ($issues as $i)
                    <div class="border-b border-line py-3 text-sm last:border-0" wire:key="i-{{ $i->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-semibold">{{ $i->unit->unit_no }} · {{ $i->unit->blood_group?->label() }}</p>
                                <p class="text-xs text-ink-muted">Out {{ $i->issued_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }} by {{ $i->user?->name }}, to {{ $i->received_by }}
                                    @if ($i->releasedBy) · <span class="text-warning">before cross-match, on Dr {{ $i->releasedBy->name }}'s word</span> @endif</p>
                                @if ($i->isReturned())
                                    <p class="text-xs text-ink-muted">Came back {{ $i->returned_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }}: {{ $i->return_reason }}</p>
                                @elseif ($i->transfusion_started_at)
                                    <p class="text-xs text-ink-muted">Transfused {{ $i->transfusion_started_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }}
                                        {{ $i->transfusion_ended_at ? 'to '.$i->transfusion_ended_at->timezone(DoseSchedule::TIMEZONE)->format('g:i A') : '(running)' }}</p>
                                @endif
                                @foreach ($i->reactions as $re)
                                    <p class="text-xs" data-reaction><x-ui.badge :variant="$re->severity->badge()">{{ $re->severity->label() }}</x-ui.badge>
                                        {{ $re->kind->label() }}, {{ $re->noticed_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }}{{ $re->details ? ': '.$re->details : '' }}</p>
                                @endforeach
                            </div>
                            <div class="flex flex-wrap gap-1">
                                <x-ui.button size="sm" variant="ghost" href="{{ route('health.print', ['kind' => 'blood', 'id' => $i->id]) }}" target="_blank" data-print-issue>Issue slip</x-ui.button>
                                @unless ($i->isReturned())
                                    <x-ui.button size="sm" variant="secondary" wire:click="openIssue({{ $i->id }}, 'bb-transfusion')" data-transfusion>Transfusion times</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="openIssue({{ $i->id }}, 'bb-reaction')" data-report-reaction>Reaction</x-ui.button>
                                    @unless ($i->transfusion_started_at)
                                        <x-ui.button size="sm" variant="ghost" wire:click="openIssue({{ $i->id }}, 'bb-return')" data-return-unit>Came back</x-ui.button>
                                    @endunless
                                @endunless
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-ink-muted">Nothing issued yet.</p>
                @endforelse
            </x-ui.card>
        </div>

        <div class="min-w-0 space-y-4">
            <x-ui.card class="p-5">
                <h3 class="mb-3 text-sm font-semibold text-ink">Patient's group</h3>
                @if ($request->isOpen())
                    <form wire:submit="saveGroup" class="flex items-end gap-2" data-group-patient>
                        <div class="min-w-0 flex-1" wire:key="sel-group-{{ $group }}">
                            <x-ui.select wire:model="group" aria-label="Group">
                                <option value="">Not grouped</option>
                                @foreach (BloodGroup::cases() as $g)
                                    <option value="{{ $g->value }}">{{ $g->label() }}</option>
                                @endforeach
                            </x-ui.select>
                        </div>
                        <x-ui.button type="submit" variant="secondary">Save</x-ui.button>
                    </form>
                    <x-ui.error :messages="$errors->get('group')" />
                @else
                    <p class="text-sm">{{ $request->patient_group?->label() ?? 'Not grouped' }}</p>
                @endif
            </x-ui.card>

            <x-ui.card class="p-5" data-crossmatches>
                <h3 class="mb-3 text-sm font-semibold text-ink">Cross-matches</h3>
                @forelse ($matches as $m)
                    <p class="text-sm" wire:key="m-{{ $m->id }}">{{ $m->unit?->unit_no }} ·
                        <span @class(['text-success' => $m->result === CrossmatchResult::Compatible, 'text-danger' => $m->result !== CrossmatchResult::Compatible])>{{ $m->result->label() }}</span>
                        <span class="block text-xs text-ink-faint">{{ $m->done_at->timezone(DoseSchedule::TIMEZONE)->format('d M g:i A') }} · {{ $m->user?->name }}
                            {{ $m->method ? ' · '.$m->method : '' }}</span>
                    </p>
                @empty
                    <p class="text-sm text-ink-muted">{{ $request->component->isRedCells() ? 'None yet.' : 'Not needed: plasma and platelets go by group.' }}</p>
                @endforelse
            </x-ui.card>
        </div>
    </div>

    @include('livewire.blood-bank.partials.request-modals')
</div>
