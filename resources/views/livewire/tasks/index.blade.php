<?php

use App\Actions\ProjectTasks;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\BatchExpiry;
use App\Support\ProjectScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The task board (App\Actions\ProjectTasks): the tasks on
 * the projects this user may see (ProjectScope), as a list, as a board with a
 * column per status, or only their own. Anyone who sees a project adds and
 * moves its tasks; no amounts show here, and hours only to someone who may
 * see the team's (Sales or Payroll access).
 */
new #[Layout('layouts.app')] #[Title('Tasks')] class extends Component
{
    use Toasts, WithPagination;

    protected const VIEWS = ['list' => 'List', 'board' => 'Board', 'mine' => 'My tasks'];

    /** The most cards a board column shows. */
    protected const COLUMN = 100;

    #[Url]
    public string $view = '';

    #[Url(as: 'project')]
    public string $projectFilter = '';

    #[Url(as: 'who')]
    public string $employeeFilter = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'open';

    public ?int $editingId = null;
    public string $projectId = '';
    public string $title = '';
    public string $details = '';
    public string $employeeId = '';
    public string $dueOn = '';
    public string $status = 'todo';

    public function mount(): void
    {
        if (! isset(self::VIEWS[$this->view])) {
            // Someone here only to do the work starts on their own.
            $this->view = ! ProjectScope::seesMoney(Auth::user()) && $this->ownEmployee() !== null ? 'mine' : 'list';
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['view', 'projectFilter', 'employeeFilter', 'statusFilter'], true)) {
            $this->resetPage();
        }
    }

    protected function ownEmployee(): ?Employee
    {
        return Employee::query()->where('user_id', Auth::id())->where('is_active', true)->first();
    }

    protected function projects(): Builder
    {
        return ProjectScope::apply(Project::query(), Auth::user());
    }

    protected function tasks(): Builder
    {
        return ProjectScope::apply(ProjectTask::query(), Auth::user(), 'project_id');
    }

    public function open(?int $id = null, string $status = 'todo'): void
    {
        $task = $id !== null ? $this->tasks()->findOrFail($id) : null;
        $this->resetErrorBag();
        $this->editingId = $task?->id;
        $this->projectId = (string) ($task?->project_id ?? $this->projectFilter);
        $this->title = $task?->title ?? '';
        $this->details = (string) $task?->details;
        $this->employeeId = (string) ($task !== null ? $task->employee_id : ($this->view === 'mine' ? $this->ownEmployee()?->id : ''));
        $this->dueOn = $task?->due_on?->toDateString() ?? '';
        $this->status = $task?->status->value ?? (TaskStatus::tryFrom($status) ?? TaskStatus::ToDo)->value;
        $this->dispatch('open-modal', name: 'task-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $task = $this->editingId !== null ? $this->tasks()->findOrFail($this->editingId) : null;
        $project = $task !== null ? $task->project : $this->projects()->find((int) $this->projectId);

        if ($project === null) {
            $this->addError('projectId', 'Choose the project.');

            return;
        }

        ProjectTasks::save($project, $task, ['title' => $this->title, 'details' => $this->details, 'employeeId' => $this->employeeId, 'dueOn' => $this->dueOn, 'status' => $this->status], Auth::id());
        $this->dispatch('close-modal', name: 'task-form');
        $this->toastSuccess($task !== null ? 'Task saved.' : 'Task added.');
    }

    public function move(int $id, string $status): void
    {
        $this->resetErrorBag();
        $task = $this->tasks()->findOrFail($id);
        $to = TaskStatus::tryFrom($status) ?? abort(404);

        if ($task->status !== $to) {
            ProjectTasks::move($task, $to);
            $this->toastSuccess($to === TaskStatus::Done ? 'Done.' : 'Moved to '.$to->label().'.');
        }
    }

    public function remove(int $id): void
    {
        $this->resetErrorBag();
        $task = $this->tasks()->findOrFail($id);
        abort_unless($task->user_id === Auth::id() || ProjectScope::seesMoney(Auth::user()), 403);

        ProjectTasks::remove($task);
        $this->toastSuccess('Task removed.');
    }

    public function with(): array
    {
        $own = $this->ownEmployee();
        $hours = ProjectScope::seesMoney(Auth::user()) || ProjectScope::seesCosts(Auth::user());

        // Tasks of finished projects show only when that project is chosen.
        $query = $this->tasks()->with(['project', 'employee'])
            ->when($hours, fn ($q) => $q->withSum('timesheets', 'hours'))
            ->when($this->projectFilter !== '', fn ($q) => $q->where('project_id', (int) $this->projectFilter), fn ($q) => $q->whereHas('project', fn ($p) => $p->where('status', ProjectStatus::Active)))
            ->when($this->view === 'mine', fn ($q) => $q->where('employee_id', $own?->id ?? 0))
            ->when($this->view !== 'mine' && $this->employeeFilter !== '', fn ($q) => $this->employeeFilter === 'none' ? $q->whereNull('employee_id') : $q->where('employee_id', (int) $this->employeeFilter));

        $columns = [];

        if ($this->view === 'board') {
            foreach (TaskStatus::cases() as $status) {
                $column = (clone $query)->where('status', $status);
                $columns[] = [
                    'status' => $status,
                    'count' => (clone $column)->count(),
                    'tasks' => ($status === TaskStatus::Done ? $column->orderByDesc('done_at')->orderByDesc('id') : $column->byDue())->limit(self::COLUMN)->get(),
                ];
            }
        }

        $active = $this->projects()->where('status', ProjectStatus::Active)->orderByDesc('number')->get(['id', 'number', 'name']);
        // A chosen finished project, or the one of the task being looked at, stays in the lists.
        $chosen = $this->projects()->whereIn('id', array_filter([(int) $this->projectFilter, (int) $this->projectId]))->whereNotIn('id', $active->pluck('id'))->get(['id', 'number', 'name']);

        return [
            'views' => self::VIEWS,
            'own' => $own,
            'seesHours' => $hours,
            'logsHours' => $own !== null || ProjectScope::seesCosts(Auth::user()),
            'mayRemoveAny' => ProjectScope::seesMoney(Auth::user()),
            'columns' => $columns,
            'list' => $this->view === 'board' ? null : $query
                ->when($this->statusFilter === 'open', fn ($q) => $q->where('status', '<>', TaskStatus::Done))
                ->when(TaskStatus::tryFrom($this->statusFilter), fn ($q, $status) => $q->where('status', $status))
                ->orderByRaw('status = ?', [TaskStatus::Done->value])->byDue()->paginate(50),
            'projects' => $active,
            'filterProjects' => $active->concat($chosen),
            'staff' => Employee::query()->where(fn ($q) => $q->where('is_active', true)->orWhere('id', (int) $this->employeeId))->orderBy('name')->get(['id', 'name', 'designation']),
            'today' => BatchExpiry::today(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Who does what on each project, and by when">Tasks</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="task-view" wire:model.live="view" :options="$views" label="View" class="w-full max-w-sm" />
        <x-ui.button wire:click="open" data-new-task>New Task</x-ui.button>
    </div>

    <div class="mb-4 grid gap-3 sm:grid-cols-3">
        <x-ui.field label="Project" name="projectFilter" for="taskProjectFilter">
            <select wire:model.live="projectFilter" id="taskProjectFilter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="">Every active project</option>
                @foreach ($filterProjects as $project)
                    <option value="{{ $project->id }}">{{ $project->reference() }} · {{ $project->name }}</option>
                @endforeach
            </select>
        </x-ui.field>
        @if ($view !== 'mine')
            <x-ui.field label="Who" name="employeeFilter" for="taskWhoFilter">
                <select wire:model.live="employeeFilter" id="taskWhoFilter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Everyone</option>
                    <option value="none">Nobody yet</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
        @endif
        @if ($view !== 'board')
            <x-ui.field label="Status" name="statusFilter" for="taskStatusFilter">
                <select wire:model.live="statusFilter" id="taskStatusFilter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="open">Not done</option>
                    <option value="">All</option>
                    @foreach (\App\Enums\TaskStatus::options() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </x-ui.field>
        @endif
    </div>

    <x-ui.error :messages="$errors->get('task')" class="mb-3" />

    @if ($view === 'board')
        {{-- Drag a card to another column, or use its menu (touch and keyboard). --}}
        <div class="grid gap-4 md:grid-cols-3" data-task-board>
            @foreach ($columns as $column)
                <section
                    wire:key="column-{{ $column['status']->value }}"
                    data-column="{{ $column['status']->value }}"
                    aria-label="{{ $column['status']->label() }}"
                    x-data="{ over: false }"
                    x-on:dragover.prevent="over = true"
                    x-on:dragleave="over = false"
                    x-on:drop.prevent="over = false; const id = Number($event.dataTransfer.getData('text/plain')); if (id) $wire.move(id, '{{ $column['status']->value }}')"
                    class="min-w-0 rounded-2xl border border-line bg-surface-sunken/60 p-3"
                    :class="over && 'ring-2 ring-link'"
                >
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-ink">{{ $column['status']->label() }} <span class="font-normal text-ink-faint">{{ $column['count'] }}</span></h2>
                        <x-ui.button size="sm" variant="ghost" wire:click="open(null, '{{ $column['status']->value }}')" aria-label="New task in {{ $column['status']->label() }}">Add</x-ui.button>
                    </div>
                    <div class="space-y-2">
                        @forelse ($column['tasks'] as $task)
                            <article wire:key="card-{{ $task->id }}" @if ($task->project->isActive()) draggable="true" x-on:dragstart="$event.dataTransfer.setData('text/plain', '{{ $task->id }}')" @endif @class(['rounded-xl border border-line bg-surface p-3 shadow-soft', 'cursor-grab' => $task->project->isActive()]) data-task="{{ $task->id }}">
                                <div class="flex items-start justify-between gap-2">
                                    <button type="button" wire:click="open({{ $task->id }})" class="min-w-0 break-words text-left text-sm font-semibold text-ink hover:text-link">{{ $task->title }}</button>
                                    @include('livewire.tasks.partials.menu')
                                </div>
                                <p class="mt-1 text-xs text-ink-faint">{{ $task->project->name }}</p>
                                <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-ink-muted">
                                    <span>{{ $task->employee?->name ?? 'Nobody yet' }}</span>
                                    @include('livewire.tasks.partials.due')
                                </div>
                            </article>
                        @empty
                            <p class="px-1 py-4 text-center text-xs text-ink-faint">Nothing here.</p>
                        @endforelse
                        @if ($column['count'] > $column['tasks']->count())
                            <p class="px-1 text-center text-xs text-ink-faint">Showing {{ $column['tasks']->count() }} of {{ $column['count'] }}. Choose a project, or use the list for the rest.</p>
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    @elseif ($view === 'mine' && $own === null)
        <x-ui.empty-state title="Your login isn’t linked to a staff record" description="Ask whoever manages your team to link it on Staff. Then the tasks given to you show here." />
    @elseif ($list->isEmpty())
        <x-ui.empty-state title="No tasks here" :description="$view === 'mine' ? 'Tasks given to you show here.' : 'Add what needs doing on a project, who does it and by when.'" />
    @else
        <x-ui.table stack :headers="array_merge(['Task'], $view === 'mine' ? [] : ['Who'], ['Due', 'Status'], $seesHours ? ['Hours'] : [], [''])" data-task-list>
            @foreach ($list as $task)
                <tr wire:key="task-{{ $task->id }}" data-task="{{ $task->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm">
                        <button type="button" wire:click="open({{ $task->id }})" class="text-left font-semibold text-ink hover:text-link">{{ $task->title }}</button>
                        <span class="block text-xs text-ink-faint">{{ $task->project->reference() }} · {{ $task->project->name }}</span>
                    </td>
                    @if ($view !== 'mine')
                        <td data-label="Who" class="px-4 py-2.5 text-sm text-ink-muted">{{ $task->employee?->name ?? 'Nobody yet' }}</td>
                    @endif
                    <td data-label="Due" class="whitespace-nowrap px-4 py-2.5 text-sm text-ink-muted">@include('livewire.tasks.partials.due')</td>
                    <td data-label="Status" class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$task->status->variant()">{{ $task->status->label() }}</x-ui.badge></td>
                    @if ($seesHours)
                        <td data-label="Hours" class="px-4 py-2.5 text-sm tabular-nums text-ink-muted" data-task-hours>{{ $task->timesheets_sum_hours ? rtrim(rtrim(number_format((float) $task->timesheets_sum_hours, 2), '0'), '.') : '—' }}</td>
                    @endif
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">@include('livewire.tasks.partials.menu')</td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $list->links() }}</div>
    @endif

    <x-ui.modal name="task-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-task-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Task' : 'New task' }}</h2>
            <x-ui.error :messages="$errors->get('task')" />
            <x-ui.field label="Task" name="title" for="taskTitle"><x-ui.input wire:model="title" id="taskTitle" maxlength="160" placeholder="Home page design" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Project" name="projectId" for="taskProject">
                    @if ($editingId)
                        <p class="py-2 text-sm text-ink">{{ $filterProjects->firstWhere('id', (int) $projectId)?->name }}</p>
                    @else
                        <select wire:model="projectId" id="taskProject" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">Choose…</option>
                            @foreach ($projects as $project)
                                <option value="{{ $project->id }}">{{ $project->reference() }} · {{ $project->name }}</option>
                            @endforeach
                        </select>
                    @endif
                </x-ui.field>
                <x-ui.field label="Who" name="employeeId" for="taskWho" help="Joins the project’s team if they aren’t on it">
                    <select wire:model="employeeId" id="taskWho" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Nobody yet</option>
                        @foreach ($staff as $person)
                            <option value="{{ $person->id }}">{{ $person->name }}{{ $person->designation ? ' · '.$person->designation : '' }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Due" name="dueOn" for="taskDue" help="Optional"><x-ui.input wire:model="dueOn" id="taskDue" type="date" /></x-ui.field>
                <x-ui.field label="Status" name="status" for="taskStatus">
                    <select wire:model="status" id="taskStatus" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        @foreach (\App\Enums\TaskStatus::options() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
            <x-ui.field label="Details" name="details" for="taskDetails" help="Optional"><textarea wire:model="details" id="taskDetails" rows="4" maxlength="5000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'task-form' })">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
