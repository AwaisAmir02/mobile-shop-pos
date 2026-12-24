<?php

use App\Actions\InpatientCharts;
use App\Enums\HealthTool;
use App\Enums\InpatientNoteKind;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\InpatientNote;
use App\Models\Doctor;
use App\Support\ChartAccess;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The dated notes on an admission's chart: the doctor's progress notes and
 * ward rounds, and the nurses' notes, newest first. A note is written once;
 * one written in error is struck out with a reason and stays, crossed out.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $admissionId;

    public string $kind = 'nursing';
    public string $noteBody = '';
    public string $noteAt = '';
    public string $filter = '';

    public ?int $strikeId = null;
    public string $strikeReason = '';

    public function mount(int $admissionId): void
    {
        $this->admissionId = $this->admission()->id;
        $mine = PatientScope::employeeIdFor(Auth::user());
        $this->kind = $mine && Doctor::query()->where('employee_id', $mine)->exists() ? InpatientNoteKind::Doctor->value : InpatientNoteKind::Nursing->value;
    }

    public function save(): void
    {
        $kind = InpatientNoteKind::tryFrom($this->kind) ?? InpatientNoteKind::Nursing;

        try {
            InpatientCharts::addNote($this->admission(), $kind, $this->noteBody, $this->noteAt !== '' ? str_replace('T', ' ', $this->noteAt) : null, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset(['noteBody', 'noteAt']);
        $this->toastSuccess('Note added.');
    }

    public function openStrike(int $id): void
    {
        $this->strikeId = InpatientNote::query()->where('admission_id', $this->admission()->id)->findOrFail($id)->id;
        $this->strikeReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'note-strike');
    }

    public function strike(): void
    {
        try {
            InpatientCharts::strikeOut(InpatientNote::query()->where('admission_id', $this->admission()->id)->findOrFail($this->strikeId), $this->strikeReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'note-strike');
        $this->toastSuccess('Struck out.');
    }

    protected function admission(): Admission
    {
        $admission = Admission::with('patient')->findOrFail($this->admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);

        return $admission;
    }

    public function with(): array
    {
        $admission = $this->admission();

        return [
            'open' => $admission->isOpen(),
            'notes' => InpatientNote::query()->with('user:id,name', 'voider:id,name')->where('admission_id', $admission->id)
                ->when(InpatientNoteKind::tryFrom($this->filter), fn ($q, $k) => $q->where('kind', $k->value))
                ->orderByDesc('written_at')->orderByDesc('id')->limit(200)->get(),
        ];
    }
}; ?>

<div class="space-y-4" data-chart-notes>
    @if ($open)
        <x-ui.card class="p-5">
            <form wire:submit="save" class="space-y-3" data-note-form>
                <div class="flex flex-wrap items-end gap-3">
                    <x-ui.segmented name="kind" wire:model="kind"
                        :options="collect(InpatientNoteKind::cases())->mapWithKeys(fn ($k) => [$k->value => $k->label()])->all()" label="Kind of note" class="w-full sm:w-auto sm:min-w-[18rem]" />
                    <div class="w-full sm:w-56">
                        <x-ui.field label="Written at (empty for now)" name="noteAt" for="noteAt"><x-ui.input type="datetime-local" wire:model="noteAt" id="noteAt" /></x-ui.field>
                    </div>
                </div>
                <x-ui.field label="Note" name="noteBody" for="noteBody" help="Kept encrypted.">
                    <textarea wire:model="noteBody" id="noteBody" rows="4"
                        class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
                </x-ui.field>
                <div class="flex justify-end"><x-ui.button type="submit">Add note</x-ui.button></div>
            </form>
        </x-ui.card>
    @endif

    <x-ui.card class="p-5">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-ink">Notes</h3>
            <x-ui.select wire:model.live="filter" aria-label="Show" class="w-44">
                <option value="">All notes</option>
                @foreach (InpatientNoteKind::cases() as $k)
                    <option value="{{ $k->value }}">{{ $k->label() }}s</option>
                @endforeach
            </x-ui.select>
        </div>
        @forelse ($notes as $note)
            <div class="border-b border-line py-3 last:border-0" wire:key="n-{{ $note->id }}" data-note="{{ $note->id }}">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-ink-faint">
                        <x-ui.badge :variant="$note->kind === InpatientNoteKind::Doctor ? 'brand' : 'neutral'">{{ $note->kind->label() }}</x-ui.badge>
                        {{ $note->written_at->timezone('Asia/Karachi')->format('D d M, g:i A') }} · {{ $note->user?->name }}
                    </p>
                    @if ($open && ! $note->isStruckOut())
                        <x-ui.button size="sm" variant="ghost" wire:click="openStrike({{ $note->id }})">Strike out</x-ui.button>
                    @endif
                </div>
                <p @class(['mt-1 whitespace-pre-line text-sm', 'text-ink-faint line-through' => $note->isStruckOut()])>{{ $note->body }}</p>
                @if ($note->isStruckOut())
                    <p class="mt-1 text-xs text-ink-muted">Struck out by {{ $note->voider?->name }}, {{ $note->voided_at->timezone('Asia/Karachi')->format('d M g:i A') }}: {{ $note->void_reason }}</p>
                @endif
            </div>
        @empty
            <p class="text-sm text-ink-muted">No notes yet.</p>
        @endforelse
    </x-ui.card>

    <x-ui.modal name="note-strike" max-width="md">
        <form wire:submit="strike" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Strike out this note?</h2>
            <p class="text-sm text-ink-muted">It stays on the chart, crossed out, with your reason.</p>
            <x-ui.field label="Why" name="strikeReason" for="nStrike"><x-ui.input wire:model="strikeReason" id="nStrike" placeholder="Wrong patient…" /></x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit" variant="secondary">Strike out</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
