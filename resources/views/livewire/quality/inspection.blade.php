<?php

use App\Actions\InspectionFiles;
use App\Actions\InspectionPlans;
use App\Actions\InspectionResults;
use App\Actions\Inspections;
use App\Enums\CheckKind;
use App\Enums\InspectionStage;
use App\Enums\RejectedGoodsStatus;
use App\Enums\RejectReason;
use App\Livewire\Concerns\Toasts;
use App\Models\Inspection;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One inspection: answer its checks and say how much passed; then what failed goes back, and its files. */
new #[Layout('layouts.app')] #[Title('Inspection')] class extends Component
{
    use Toasts, WithFileUploads;

    public Inspection $inspection;

    public string $accepted = '';
    public string $rejectReason = '';
    public string $note = '';

    /** @var array<int|string, string> check id => answer */
    public array $answers = [];

    public string $returnedOn = '';
    public string $returnNote = '';

    public $upload = null;

    public function mount(Inspection $inspection): void
    {
        $this->inspection = $inspection;
        $this->accepted = Quantity::plain($inspection->quantity);
        $this->returnedOn = BatchExpiry::today();
    }

    public function post(): void
    {
        $this->resetErrorBag();
        Inspections::post($this->inspection, $this->accepted, $this->rejectReason, $this->answers, $this->note, Auth::id());
        $this->inspection->refresh();
        $this->toastSuccess((float) $this->inspection->accepted > 0 ? 'Inspected: what passed is in stock.' : 'Inspected: none of it went into stock.');
    }

    public function cancelInspection(): void
    {
        $this->resetErrorBag();
        Inspections::cancel($this->inspection);
        $this->inspection->refresh();
        $this->toastSuccess('Cancelled.');
    }

    public function sentBack(): void
    {
        $this->resetErrorBag();
        Inspections::sentBack($this->inspection, $this->returnedOn, $this->returnNote);
        $this->inspection->refresh();
        $this->toastSuccess('Recorded as sent back.');
    }

    public function updatedUpload(): void
    {
        $this->resetErrorBag('upload');
        $this->validate(['upload' => ['required', 'file', 'max:'.config('deliverables.max_mb') * 1024]]);

        try {
            InspectionFiles::attach($this->inspection, $this->upload, Auth::id());
            $this->toastSuccess('File kept with the inspection.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
        }

        $this->upload = null;
    }

    public function removeFile(int $id): void
    {
        InspectionFiles::remove($this->inspection->files()->findOrFail($id));
    }

    public function download(int $id): StreamedResponse
    {
        return InspectionFiles::download($this->inspection->files()->findOrFail($id));
    }

    public function with(): array
    {
        $inspection = $this->inspection->load(['product', 'vendor', 'branch', 'grnLine.grn', 'productionRun', 'inspector', 'files']);
        $awaiting = $inspection->isAwaiting();

        return [
            'unit' => $inspection->product?->unit,
            'awaiting' => $awaiting,
            'checks' => $awaiting && $inspection->product !== null ? InspectionPlans::checks($inspection->product, InspectionStage::Incoming) : collect(),
            'reasons' => RejectReason::cases(),
            'measure' => CheckKind::Measure,
            'pass' => InspectionResults::PASS,
            'fail' => InspectionResults::FAIL,
            'made' => $inspection->stage === InspectionStage::Final,
            'returned' => $inspection->return_status === RejectedGoodsStatus::Returned,
            'toReturn' => $inspection->return_status === RejectedGoodsStatus::AwaitingReturn && $inspection->cancelled_at === null,
            'failing' => $awaiting && is_numeric($this->accepted) && Quantity::compare($this->accepted, $inspection->quantity) < 0,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('quality.index') }}" back-label="Quality" subtitle="{{ $inspection->stage->label() }} · {{ $inspection->status->label() }}">{{ $inspection->reference() }} · {{ $inspection->product?->name }}</x-ui.page-header>
    </x-slot>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="What it is" data-inspection-details>
                <dl class="grid grid-cols-1 gap-3 p-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-ink-faint">Quantity</dt><dd class="font-semibold text-ink">{{ $unit?->amount($inspection->quantity) }}</dd></div>
                    <div><dt class="text-ink-faint">{{ $made ? 'Made on' : 'Arrived on' }}</dt><dd class="text-ink">{{ $inspection->received_on->format('d M Y') }}</dd></div>
                    @if ($inspection->vendor)
                        <div><dt class="text-ink-faint">Supplier</dt><dd class="text-ink">{{ $inspection->vendor->name }}</dd></div>
                    @endif
                    @if ($inspection->grnLine?->grn)
                        <div><dt class="text-ink-faint">Goods receipt</dt><dd class="text-ink">{{ $inspection->grnLine->grn->number() }}</dd></div>
                    @endif
                    @if ($inspection->branch)
                        <div><dt class="text-ink-faint">Branch</dt><dd class="text-ink">{{ $inspection->branch->name }}</dd></div>
                    @endif
                    @if (! $awaiting && $inspection->inspected_at)
                        <div><dt class="text-ink-faint">Inspected</dt><dd class="text-ink">{{ $inspection->inspected_at->copy()->timezone('Asia/Karachi')->format('d M Y, g:i a') }}{{ $inspection->inspector ? ' by '.$inspection->inspector->name : '' }}</dd></div>
                    @endif
                </dl>
                @if ($awaiting)
                    <p class="border-t border-line px-4 py-3 text-sm text-ink-muted">Not in stock yet, and not owed to the supplier: what passes goes into stock, owed like any purchase, as you post this.</p>
                @endif
            </x-ui.card>

            @if ($awaiting)
                <x-ui.card title="Inspect" description="Answer each check and say how much passed" data-inspect>
                    <form wire:submit="post" class="space-y-4 p-4">
                        @foreach ($checks as $check)
                            <div class="grid grid-cols-1 gap-1 sm:grid-cols-2 sm:items-center" wire:key="check-{{ $check->id }}">
                                <label for="answer-{{ $check->id }}" class="text-sm text-ink">{{ $check->name }} <span class="text-xs text-ink-faint">{{ $check->limits() }}</span></label>
                                @if ($check->kind === $measure)
                                    <x-ui.input wire:model="answers.{{ $check->id }}" id="answer-{{ $check->id }}" type="number" step="any" />
                                @else
                                    <select wire:model="answers.{{ $check->id }}" id="answer-{{ $check->id }}" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                        <option value="">Choose…</option>
                                        <option value="{{ $pass }}">Pass</option>
                                        <option value="{{ $fail }}">Fail</option>
                                    </select>
                                @endif
                                <x-ui.error class="sm:col-span-2" :messages="$errors->get('results.'.$check->id)" />
                            </div>
                        @endforeach
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-ui.field label="Passed" name="accepted" for="inspectAccepted" help="Of {{ $unit?->amount($inspection->quantity) }}; the rest failed">
                                <x-ui.input wire:model.live.debounce.400ms="accepted" id="inspectAccepted" type="number" min="0" step="any" />
                            </x-ui.field>
                            @if ($failing)
                                <x-ui.field label="Why the rest failed" name="rejectReason" for="inspectReason">
                                    <select wire:model="rejectReason" id="inspectReason" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                        <option value="">Choose…</option>
                                        @foreach ($reasons as $reason)
                                            <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                                        @endforeach
                                    </select>
                                </x-ui.field>
                            @endif
                        </div>
                        <x-ui.field label="Note" name="note" for="inspectNote" help="Optional"><x-ui.input wire:model="note" id="inspectNote" maxlength="500" /></x-ui.field>
                        <div class="flex flex-wrap justify-between gap-3">
                            @if ($inspection->grn_line_id === null)
                                <x-ui.button type="button" variant="ghost" wire:click="cancelInspection" confirm="Cancel {{ $inspection->reference() }}? Use this only if the goods never arrived.">They never arrived</x-ui.button>
                            @else
                                <span></span>
                            @endif
                            <x-ui.button type="submit" confirm="Post {{ $inspection->reference() }}? What passed goes into stock." data-post-inspection>Post inspection</x-ui.button>
                        </div>
                        <x-ui.error :messages="$errors->get('cancel')" />
                    </form>
                </x-ui.card>
            @elseif ($inspection->cancelled_at === null)
                <x-ui.card title="Result" data-inspection-result>
                    <div class="grid grid-cols-2 gap-3 p-4 text-sm">
                        <div><p class="text-ink-faint">Passed</p><p class="text-lg font-semibold text-success">{{ $unit?->amount($inspection->accepted) }}</p></div>
                        <div><p class="text-ink-faint">Failed</p><p @class(['text-lg font-semibold', 'text-danger' => (float) $inspection->rejected > 0, 'text-ink-faint' => (float) $inspection->rejected == 0])>{{ $unit?->amount($inspection->rejected) }}</p>
                            @if ($inspection->reject_reason)<p class="text-xs text-ink-muted">{{ $inspection->reject_reason->label() }}</p>@endif</div>
                    </div>
                    @if (! empty($inspection->results))
                        <ul class="divide-y divide-line border-t border-line text-sm" data-results>
                            @foreach ($inspection->results as $i => $result)
                                <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="result-{{ $i }}">
                                    <span class="text-ink">{{ $result['name'] }} <span class="text-xs text-ink-faint">{{ $result['limits'] }}</span></span>
                                    <span @class(['font-semibold', 'text-success' => $result['passed'], 'text-danger' => ! $result['passed']])>{{ $result['value'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($inspection->note)<p class="border-t border-line px-4 py-3 text-sm text-ink-muted">{{ $inspection->note }}</p>@endif
                </x-ui.card>
            @endif
        </div>

        <div class="space-y-6">
            @if ($toReturn)
                <x-ui.card title="Send back to the supplier" description="Never in stock and never owed, so no money moves" data-return-rejected>
                    <form wire:submit="sentBack" class="space-y-3 p-4">
                        <p class="text-sm text-ink">{{ $unit?->amount($inspection->rejected) }} of {{ $inspection->product?->name }} to {{ $inspection->vendor?->name ?? 'the supplier' }}</p>
                        <x-ui.field label="Sent back on" name="returnedOn" for="returnedOn"><x-ui.input wire:model="returnedOn" id="returnedOn" type="date" /></x-ui.field>
                        <x-ui.field label="Note" name="returnNote" for="returnNote" help="Optional, like the gate pass or courier"><x-ui.input wire:model="returnNote" id="returnNote" maxlength="255" /></x-ui.field>
                        <x-ui.button type="submit" size="sm">Record as sent back</x-ui.button>
                    </form>
                </x-ui.card>
            @elseif ($returned)
                <x-ui.card title="Sent back">
                    <p class="p-4 text-sm text-ink">{{ $unit?->amount($inspection->rejected) }} on {{ $inspection->returned_on?->format('d M Y') }}{{ $inspection->return_note ? ' · '.$inspection->return_note : '' }}</p>
                </x-ui.card>
            @endif

            <x-ui.card title="Files" description="Certificates, photos and test reports, up to {{ config('deliverables.max_mb') }} MB each" data-inspection-files>
                <div class="space-y-3 p-4">
                    @foreach ($inspection->files as $file)
                        <div class="flex items-center justify-between gap-2 text-sm" wire:key="file-{{ $file->id }}">
                            <button type="button" wire:click="download({{ $file->id }})" class="truncate text-left text-link hover:underline">{{ $file->file_name }}</button>
                            <button type="button" wire:click="removeFile({{ $file->id }})" wire:confirm="Delete {{ $file->file_name }}?" class="shrink-0 text-xs text-ink-faint hover:text-danger">Delete</button>
                        </div>
                    @endforeach
                    <x-ui.file-input wire:model="upload" accept="" aria-label="Add a file" />
                    <div wire:loading wire:target="upload" class="text-xs text-ink-faint">Uploading…</div>
                    <x-ui.error :messages="$errors->get('upload')" />
                </div>
            </x-ui.card>

            @if (! $awaiting && $inspection->cancelled_at === null)
                <a href="{{ route('quality.issues', ['inspection' => $inspection->id]) }}" wire:navigate class="block text-sm text-link hover:underline" data-log-problem>Log a problem from this inspection</a>
            @endif
        </div>
    </div>
</div>
