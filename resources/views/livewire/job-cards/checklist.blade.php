<?php

use App\Actions\JobChecklists;
use App\Enums\CheckResult;
use App\Livewire\Concerns\Toasts;
use App\Models\ChecklistTemplate;
use App\Models\JobCard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * On a job card: the inspection checklist. Start it from a ready-made or saved
 * list, add items, mark each OK / Fault / N/A with a note. Editable while the
 * job is open; printed on the job card PDF.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $jobCardId;

    public string $template = '';
    public string $newCheck = '';
    public string $templateName = '';
    /** @var array<int, string> check id => note being typed */
    public array $notes = [];

    protected function job(): JobCard
    {
        return JobCard::findOrFail($this->jobCardId);
    }

    protected function openJob(): JobCard
    {
        $job = $this->job();
        abort_unless($job->status->isOpen(), 404);

        return $job;
    }

    public function useTemplate(): void
    {
        $job = $this->openJob();
        $list = JobChecklists::templates(Auth::user()->shop)[$this->template] ?? null;
        if ($list === null) {
            $this->addError('template', 'Choose a list.');

            return;
        }
        $this->run(fn () => JobChecklists::apply($job, $list['items']));
        $this->template = '';
    }

    public function addCheck(): void
    {
        $job = $this->openJob();
        $this->validate(['newCheck' => ['required', 'string', 'max:150']], ['newCheck.required' => 'Type the item to check.']);
        $this->run(fn () => JobChecklists::apply($job, [$this->newCheck]));
        $this->newCheck = '';
    }

    public function mark(int $id, string $result): void
    {
        $check = $this->openJob()->checks()->findOrFail($id);
        $value = CheckResult::tryFrom($result);
        JobChecklists::mark($check, $check->result === $value ? null : $value, $this->notes[$id] ?? $check->note, Auth::id());
    }

    public function saveNote(int $id): void
    {
        $check = $this->openJob()->checks()->findOrFail($id);
        JobChecklists::mark($check, $check->result, $this->notes[$id] ?? '', Auth::id());
    }

    public function removeCheck(int $id): void
    {
        $this->openJob()->checks()->findOrFail($id)->delete();
    }

    public function saveAsTemplate(): void
    {
        $job = $this->openJob();
        $this->run(fn () => JobChecklists::saveTemplate($job, $this->templateName));
        if (! $this->getErrorBag()->any()) {
            $this->toastSuccess('Saved as "'.trim($this->templateName).'".');
            $this->templateName = '';
            $this->dispatch('close-modal', name: 'save-checklist');
        }
    }

    public function deleteTemplate(int $id): void
    {
        ChecklistTemplate::findOrFail($id)->delete();
        $this->template = '';
    }

    protected function run(callable $action): void
    {
        $this->resetErrorBag();
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    public function with(): array
    {
        $job = $this->job();
        $checks = $job->checks()->get();
        foreach ($checks as $check) {
            $this->notes[$check->id] ??= (string) $check->note;
        }

        return [
            'checks' => $checks,
            'open' => $job->status->isOpen(),
            'templates' => JobChecklists::templates(Auth::user()->shop),
            'done' => $checks->whereNotNull('result')->count(),
            'faults' => $checks->where('result', CheckResult::Fault)->count(),
        ];
    }
}; ?>

<div>
    <x-ui.card title="Inspection checklist" data-job-checklist
        :description="$checks->isEmpty() ? 'Tick off what was checked' : $done.' of '.$checks->count().' checked'.($faults ? ', '.$faults.' with a fault' : '')">
        @if ($checks->isNotEmpty())
            <ul class="divide-y divide-line">
                @foreach ($checks as $check)
                    <li wire:key="jc-{{ $check->id }}" class="py-2.5" data-check="{{ $check->result?->value ?? 'none' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="min-w-0 text-sm text-ink">{{ $check->label }}</span>
                            @if ($open)
                                <span class="flex shrink-0 items-center gap-1">
                                    @foreach (CheckResult::cases() as $r)
                                        <button type="button" wire:click="mark({{ $check->id }}, '{{ $r->value }}')" aria-pressed="{{ $check->result === $r ? 'true' : 'false' }}"
                                            @class(['rounded-full border px-2.5 py-1 text-xs font-semibold',
                                                'border-success bg-success-soft text-success' => $check->result === $r && $r === CheckResult::Ok,
                                                'border-danger bg-danger-soft text-danger' => $check->result === $r && $r === CheckResult::Fault,
                                                'border-line-strong bg-surface-sunken text-ink' => $check->result === $r && $r === CheckResult::NotApplicable,
                                                'border-line text-ink-muted hover:border-line-strong' => $check->result !== $r])>{{ $r->label() }}</button>
                                    @endforeach
                                    <button type="button" wire:click="removeCheck({{ $check->id }})" class="ml-1 px-1 text-xs text-ink-faint hover:text-danger"
                                        aria-label="Remove {{ $check->label }}">✕</button>
                                </span>
                            @elseif ($check->result)
                                <x-ui.badge :variant="$check->result->variant()">{{ $check->result->label() }}</x-ui.badge>
                            @endif
                        </div>
                        @if ($open && $check->result === CheckResult::Fault)
                            <x-ui.input wire:model="notes.{{ $check->id }}" wire:blur="saveNote({{ $check->id }})" placeholder="What's wrong (optional)" maxlength="300"
                                class="mt-1.5" aria-label="Note on {{ $check->label }}" />
                        @elseif ($check->note)
                            <p class="mt-1 text-xs text-ink-muted">{{ $check->note }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($open)
            <div class="mt-3 space-y-3 border-t border-line pt-3">
                <div class="flex flex-wrap items-end gap-2">
                    <x-ui.field label="Start from a list" name="template" for="jcTemplate" class="min-w-48 flex-1">
                        <x-ui.select wire:model="template" id="jcTemplate">
                            <option value="">Choose…</option>
                            @foreach ($templates as $name => $t)
                                <option value="{{ $name }}">{{ $name }} ({{ count($t['items']) }})</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.button size="sm" variant="secondary" wire:click="useTemplate" data-use-checklist>Add items</x-ui.button>
                </div>
                <form wire:submit="addCheck" class="flex items-start gap-2">
                    <div class="flex-1"><x-ui.input wire:model="newCheck" placeholder="Another item to check" maxlength="150" aria-label="Another item to check" />
                        <x-ui.error :messages="$errors->get('newCheck')" /></div>
                    <x-ui.button type="submit" size="sm" variant="secondary">Add</x-ui.button>
                </form>
                @if ($checks->isNotEmpty())
                    <button type="button" class="text-sm font-semibold text-link" x-on:click="$dispatch('open-modal', { name: 'save-checklist' })">Save this list for other jobs</button>
                @endif
            </div>

            <x-ui.modal name="save-checklist" max-width="sm">
                <form wire:submit="saveAsTemplate" class="space-y-4 p-6">
                    <h2 class="text-lg font-bold text-ink">Save this list</h2>
                    <x-ui.field label="Name" name="templateName" for="jcTemplateName" help="The same name replaces a list you saved before">
                        <x-ui.input wire:model="templateName" id="jcTemplateName" maxlength="80" placeholder="e.g. Inverter AC service" />
                    </x-ui.field>
                    @php($own = collect($templates)->filter(fn ($t) => $t['id'] !== null))
                    @if ($own->isNotEmpty())
                        <div class="text-sm"><p class="text-xs text-ink-faint">Your saved lists</p>
                            <ul class="mt-1 space-y-1">
                                @foreach ($own as $name => $t)
                                    <li class="flex items-center justify-between gap-2"><span class="text-ink">{{ $name }}</span>
                                        <button type="button" wire:click="deleteTemplate({{ $t['id'] }})" wire:confirm="Delete the saved list {{ $name }}?"
                                            class="text-xs text-danger hover:underline">Delete</button></li>
                                @endforeach
                            </ul></div>
                    @endif
                    <div class="flex justify-end gap-3">
                        <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'save-checklist' })">Cancel</x-ui.button>
                        <x-ui.button type="submit">Save</x-ui.button>
                    </div>
                </form>
            </x-ui.modal>
        @endif
    </x-ui.card>
</div>
