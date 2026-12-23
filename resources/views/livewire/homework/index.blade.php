<?php

use App\Actions\Homework;
use App\Enums\StudentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\HomeworkEntry;
use App\Models\HomeworkNotice;
use App\Models\Student;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\ClassScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Homework diary (EducationTool::Homework, App\Actions\Homework): a section's
 * homework for a day, one line per subject, and Send to parents. Parents read
 * it on their link. A teacher limited to their own classes sees only those,
 * and writes only for their own subjects unless they are the class teacher.
 */
new #[Layout('layouts.app')] #[Title('Homework')] class extends Component
{
    use Toasts;

    #[Url(except: '')]
    public string $section = '';

    #[Url(except: '')]
    public string $date = '';

    public ?int $editingId = null;
    public string $subjectId = '';
    public string $work = '';
    public string $dueOn = '';
    public string $note = '';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        if ($this->section === '' && ($first = $this->sections()->first())) {
            $this->section = (string) $first->id;
        }

        $this->date = $this->validDate($this->date);
    }

    public function updatedDate(): void
    {
        $this->date = $this->validDate($this->date);
    }

    public function shiftDay(int $days): void
    {
        $this->date = CarbonImmutable::parse($this->date)->addDays($days)->toDateString();
    }

    public function openForm(?int $id = null): void
    {
        $entry = $id ? $this->entry($id) : null;
        $this->editingId = $entry?->id;
        $this->subjectId = (string) $entry?->subject_id;
        $this->work = (string) $entry?->work;
        $this->dueOn = (string) ($entry?->due_on?->toDateString() ?? CarbonImmutable::parse($this->date)->addDay()->toDateString());
        $this->note = (string) $entry?->note;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'homework-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();

        try {
            Homework::save($this->editingId ? $this->entry($this->editingId) : null, Auth::user()->shop, Auth::user(), [
                'class_section_id' => $this->section,
                'subject_id' => $this->subjectId,
                'set_on' => $this->date,
                'due_on' => $this->dueOn,
                'work' => $this->work,
                'note' => $this->note,
            ]);
        } catch (ValidationException $e) {
            $fields = ['subject_id' => 'subjectId', 'due_on' => 'dueOn', 'class_section_id' => 'work', 'set_on' => 'work'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$fields[$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'homework-form');
        $this->toastSuccess('Saved in the diary.');
    }

    public function delete(int $id): void
    {
        try {
            Homework::delete($this->entry($id), Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Removed from the diary.');
    }

    public function send(CustomerNotifications $notifications): void
    {
        $section = $this->current();
        abort_if($section === null, 404);

        try {
            $result = Homework::send($section, $this->date, $notifications);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $text = 'Diary sent for '.$result['sent'].' '.str('child')->plural($result['sent']).'.';
        $text .= $result['failed'] ? ' '.$result['failed'].' couldn\'t be sent (see Customer Messages).' : '';
        $this->toastSuccess($result['skipped'] && ! $result['sent'] && ! $result['failed'] ? 'Every family already has today\'s diary.' : $text);
    }

    protected function entry(int $id): HomeworkEntry
    {
        $entry = HomeworkEntry::findOrFail($id);
        abort_unless(ClassScope::allows(Auth::user(), $entry->class_section_id), 403);

        return $entry;
    }

    protected function sections()
    {
        return ClassScope::apply(ClassSection::query()->with('schoolClass'), Auth::user(), 'id')->get()
            ->sortBy(fn (ClassSection $s) => sprintf('%05d-%s', $s->schoolClass?->sort_order ?? 0, $s->name))->values();
    }

    protected function current(): ?ClassSection
    {
        $id = (int) $this->section;

        return $id && ClassScope::allows(Auth::user(), $id) ? ClassSection::with('schoolClass')->find($id) : null;
    }

    protected function validDate(string $date): string
    {
        try {
            return $date !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $date)->toDateString() : BatchExpiry::today();
        } catch (\Throwable) {
            return BatchExpiry::today();
        }
    }

    public function with(): array
    {
        $user = Auth::user();
        $section = $this->current();
        $entries = $section ? Homework::day($section->id, $this->date) : collect();

        return [
            'sections' => $this->sections(),
            'current' => $section,
            'entries' => $entries,
            'subjects' => $section ? Homework::subjectsFor($section->id) : collect(),
            'canSend' => Homework::canSend($user->shop),
            'children' => $section ? Student::query()->where('class_section_id', $section->id)->where('status', StudentStatus::Active->value)->count() : 0,
            'sentTo' => $section ? HomeworkNotice::query()->where('class_section_id', $section->id)->whereDate('set_on', $this->date)->count() : 0,
            'today' => BatchExpiry::today(),
            'dayLabel' => CarbonImmutable::parse($this->date)->format('l j M Y'),
            'mayWrite' => fn (?int $subjectId) => $section !== null && Homework::mayWrite($user, $section->id, $subjectId),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Each section's homework for the day, for parents to read on their link">Homework</x-ui.page-header>
    </x-slot>

    @if ($sections->isEmpty())
        <x-ui.empty-state title="No classes to write for" description="Add classes and sections on Classes. A teacher limited to their own classes sees the sections they teach." />
    @else
        <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
            <div class="flex flex-wrap items-end gap-3">
                <x-ui.field label="Section" for="hwSection" class="w-56">
                    <div wire:key="hw-section-{{ $section }}">
                        <x-ui.select wire:model.live="section" id="hwSection">
                            @foreach ($sections as $s)
                                <option value="{{ $s->id }}">{{ $s->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <div class="flex items-end gap-1">
                    <x-ui.button variant="ghost" size="sm" wire:click="shiftDay(-1)" aria-label="Day before">‹</x-ui.button>
                    <x-ui.field label="Day" for="hwDate"><x-ui.input wire:model.live="date" id="hwDate" type="date" /></x-ui.field>
                    <x-ui.button variant="ghost" size="sm" wire:click="shiftDay(1)" aria-label="Next day">›</x-ui.button>
                </div>
            </div>
            <div class="flex flex-wrap gap-2" data-page-actions>
                @if ($current)
                    <x-ui.button variant="secondary" wire:click="send"
                        confirm="Send this day's diary on WhatsApp to the families of {{ $current->label() }}?" :disabled="$entries->isEmpty()" data-send-diary>Send to parents</x-ui.button>
                    <x-ui.button wire:click="openForm" data-add-homework>Add homework</x-ui.button>
                @endif
            </div>
        </div>

        @if ($current)
            <p class="mb-3 text-sm text-ink-muted" data-diary-status>
                {{ $dayLabel }}{{ $date === $today ? ' (today)' : '' }} ·
                @if ($sentTo > 0)
                    sent for {{ $sentTo }} of {{ $children }} {{ str('child')->plural($children) }}; anything added since is on their parents' link.
                @elseif (! $canSend)
                    parents read it on their link. To send it on WhatsApp, turn on Customer Messages and school alerts.
                @else
                    not sent yet.
                @endif
            </p>

            @if ($entries->isEmpty())
                <x-ui.empty-state title="Nothing in the diary for this day" description="Add each subject's homework. Parents see it on their link, and you can send it to their WhatsApp." />
            @else
                <x-ui.table :headers="['Subject', 'Homework', 'Due', '']" data-diary>
                    @foreach ($entries as $entry)
                        <tr wire:key="hw-{{ $entry->id }}" data-homework="{{ $entry->id }}">
                            <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $entry->subjectLabel() }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink">{{ $entry->work }}
                                @if ($entry->note)
                                    <span class="block text-xs text-ink-muted">Note: {{ $entry->note }}</span>
                                @endif
                                <span class="block text-xs text-ink-faint">{{ $entry->user?->name ?? '—' }}{{ $entry->notified_at ? '' : ($sentTo > 0 ? ' · added after sending' : '') }}</span>
                            </td>
                            <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $entry->due_on?->format('D j M') ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-right text-sm">
                                @if ($mayWrite($entry->subject_id))
                                    <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $entry->id }})">Edit</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="delete({{ $entry->id }})" confirm="Remove {{ $entry->subjectLabel() }} from the diary?">Remove</x-ui.button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        @endif
    @endif

    <x-ui.modal name="homework-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-homework-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit homework' : 'Add homework' }}{{ $current ? ' · '.$current->label() : '' }}</h2>
            <x-ui.field label="Subject" name="subjectId" for="hwSubject">
                <select wire:model="subjectId" id="hwSubject" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">General (no subject)</option>
                    @foreach ($subjects as $subject)
                        <option value="{{ $subject->id }}">{{ $subject->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Homework" name="work" for="hwWork" help="What to do: pages, exercises, what to learn or bring">
                <textarea wire:model="work" id="hwWork" rows="3" maxlength="1000"
                    class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Due" name="dueOn" for="hwDue" help="Optional"><x-ui.input wire:model="dueOn" id="hwDue" type="date" /></x-ui.field>
                <x-ui.field label="Note for parents" name="note" for="hwNote" help="Optional"><x-ui.input wire:model="note" id="hwNote" maxlength="500" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary"
                x-on:click="$dispatch('close-modal', { name: 'homework-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
