<?php

use App\Actions\Timesheets;
use App\Enums\CompanyTool;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\Retainer;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use App\Support\ProjectScope;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Timesheets (Company group P2, App\Actions\Timesheets): hours worked on a
 * project, its milestones and its tasks. Staff log their own (the staff record linked to
 * their login); whoever runs payroll logs anyone's and sets what an hour of
 * each person's costs. The hours cost the project; they pay nobody. A role
 * limited to its own projects logs on and sees only those (ProjectScope).
 * Hours also go on a retainer, chosen in the same list as "r" and its id.
 */
new #[Layout('layouts.app')] #[Title('Timesheets')] class extends Component
{
    use Toasts;

    #[Url(as: 'project')]
    public string $projectFilter = '';

    public string $employeeId = '';
    public string $projectId = '';
    public string $milestoneId = '';
    /** Preset by "Log hours" on a task. */
    #[Url(as: 'task')]
    public string $taskId = '';
    public string $workedOn = '';
    public string $hours = '';
    public string $note = '';

    /** @var array<int, string> employee id => hour cost typed */
    public array $hourCosts = [];

    public function mount(): void
    {
        $this->workedOn = BatchExpiry::today();
        $this->projectId = $this->projectFilter;
        $this->employeeId = (string) ($this->ownEmployee()?->id ?? '');

        foreach (Employee::query()->where('is_active', true)->get() as $employee) {
            $this->hourCosts[$employee->id] = $employee->hourly_cost !== null ? (string) (0 + $employee->hourly_cost) : '';
        }
    }

    protected function managesAll(): bool
    {
        return ProjectScope::seesCosts(Auth::user());
    }

    protected function ownEmployee(): ?Employee
    {
        return Employee::query()->where('user_id', Auth::id())->where('is_active', true)->first();
    }

    /** @return array{0: ?int, 1: ?int} the project id and the retainer id a choice names */
    protected function work(string $choice): array
    {
        return str_starts_with($choice, 'r') ? [null, (int) substr($choice, 1)] : [(int) $choice, null];
    }

    public function updatedProjectId(): void
    {
        $this->milestoneId = '';
        $this->taskId = '';
    }

    protected function usesTasks(): bool
    {
        return Auth::user()->shop->usesTool(CompanyTool::Tasks);
    }

    public function log(): void
    {
        $this->resetErrorBag();
        $employeeId = $this->managesAll() ? (int) $this->employeeId : (int) ($this->ownEmployee()?->id ?? 0);

        if ($employeeId === 0) {
            $this->addError('employeeId', $this->managesAll() ? 'Choose who worked.' : 'Your login is not linked to a staff record. Ask whoever manages your team to link it on Staff.');

            return;
        }

        [$projectId, $retainerId] = $this->work($this->projectId);

        if ($retainerId !== null ? ! ProjectScope::seesRetainers(Auth::user()) : ! ProjectScope::allows(Auth::user(), $projectId)) {
            $this->addError('projectId', 'Choose one of your projects.');

            return;
        }

        $milestoneId = $this->milestoneId !== '' ? (int) $this->milestoneId : null;
        $taskId = $this->taskId !== '' && $this->usesTasks() ? (int) $this->taskId : null;
        Timesheets::log(Auth::user()->shop_id, $employeeId, $projectId, $milestoneId, $this->workedOn, $this->hours, $this->note, Auth::id(), $taskId, $retainerId);
        $this->reset(['hours', 'note']);
        $this->toastSuccess('Hours logged.');
    }

    public function remove(int $id): void
    {
        $entry = Timesheet::query()->findOrFail($id);
        abort_unless($this->managesAll() || $entry->employee_id === $this->ownEmployee()?->id, 403);

        Timesheets::remove($entry);
        $this->toastSuccess('Entry removed.');
    }

    public function saveHourCost(int $employeeId): void
    {
        abort_unless($this->managesAll(), 403);

        Timesheets::setHourCost(Employee::query()->findOrFail($employeeId), $this->hourCosts[$employeeId] ?? '');
        $this->toastSuccess('Hour cost saved.');
    }

    public function with(): array
    {
        $own = $this->ownEmployee();
        $manages = $this->managesAll();
        [$filterProject, $filterRetainer] = $this->work($this->projectFilter);

        return [
            'retainers' => ProjectScope::seesRetainers(Auth::user()) ? Retainer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'status']) : collect(),
            'manages' => $manages,
            'own' => $own,
            'employees' => $manages ? Employee::query()->where('is_active', true)->orderBy('name')->get() : collect(),
            'projects' => ProjectScope::apply(Project::query(), Auth::user())->where('status', ProjectStatus::Active)->orderByDesc('number')->get(['id', 'number', 'name']),
            'allProjects' => ProjectScope::apply(Project::query(), Auth::user())->orderByDesc('number')->limit(300)->get(['id', 'number', 'name']),
            'milestones' => $this->projectId !== '' ? ProjectScope::apply(ProjectMilestone::query(), Auth::user(), 'project_id')->where('project_id', (int) $this->projectId)->orderBy('position')->get(['id', 'title']) : collect(),
            // Open tasks, theirs first; and the one chosen, even if it is done.
            'tasks' => $this->projectId !== '' && $this->usesTasks()
                ? ProjectScope::apply(ProjectTask::query(), Auth::user(), 'project_id')->where('project_id', (int) $this->projectId)
                    ->where(fn ($q) => $q->where('status', '<>', TaskStatus::Done)->orWhere('id', (int) $this->taskId))
                    ->orderByRaw('employee_id <=> ? desc', [$own?->id])->byDue()->limit(300)->get(['id', 'title'])
                : null,
            'entries' => ProjectScope::apply(Timesheet::query(), Auth::user(), 'project_id')->with(['employee', 'project', 'retainer', 'milestone', 'task'])
                ->when(! $manages, fn ($q) => $q->where('employee_id', $own?->id ?? 0))
                ->when($this->projectFilter !== '', fn ($q) => $filterRetainer !== null ? $q->where('retainer_id', $filterRetainer) : $q->where('project_id', $filterProject))
                ->orderByDesc('worked_on')->orderByDesc('id')->limit(200)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="\App\Support\ProjectScope::seesCosts(auth()->user()) ? 'Hours on projects, at what each hour costs' : 'Your hours on projects'">Timesheets</x-ui.page-header>
    </x-slot>

    <x-ui.card title="Log hours" class="mb-6" data-timesheet-form>
        <form wire:submit="log" class="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:items-start">
            @if ($manages)
                <x-ui.field label="Who" name="employeeId" for="tsEmployee">
                    <select wire:model="employeeId" id="tsEmployee" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}">{{ $employee->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @else
                <x-ui.field label="Who" name="employeeId" for="tsEmployee"><p class="py-2 text-sm text-ink">{{ $own?->name ?? 'Not linked to a staff record' }}</p></x-ui.field>
            @endif
            <x-ui.field :label="$retainers->isEmpty() ? 'Project' : 'Project or retainer'" name="projectId" for="tsProject">
                <select wire:model.live="projectId" id="tsProject" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($projects as $project)
                        <option value="{{ $project->id }}">{{ $project->reference() }} · {{ $project->name }}</option>
                    @endforeach
                    @include('livewire.retainers.partials.options', ['retainers' => $retainers->filter->isActive()])
                </select>
            </x-ui.field>
            <x-ui.field label="Milestone" name="milestoneId" for="tsMilestone" help="Optional">
                <select wire:model="milestoneId" id="tsMilestone" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">The project as a whole</option>
                    @foreach ($milestones as $milestone)
                        <option value="{{ $milestone->id }}">{{ $milestone->title }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($tasks !== null)
                <x-ui.field label="Task" name="taskId" for="tsTask" help="Optional">
                    <select wire:model="taskId" id="tsTask" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">No task</option>
                        @foreach ($tasks as $task)
                            <option value="{{ $task->id }}">{{ $task->title }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @endif
            <x-ui.field label="Day" name="workedOn" for="tsDay"><x-ui.input wire:model="workedOn" id="tsDay" type="date" max="{{ \App\Support\BatchExpiry::today() }}" /></x-ui.field>
            <x-ui.field label="Hours" name="hours" for="tsHours"><x-ui.input wire:model="hours" id="tsHours" type="number" min="0" max="24" step="0.25" /></x-ui.field>
            <x-ui.field label="What was done" name="note" for="tsNote" help="Optional"><x-ui.input wire:model="note" id="tsNote" maxlength="255" /></x-ui.field>
            <div class="sm:col-span-3"><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="log">Log Hours</x-ui.button></div>
        </form>
    </x-ui.card>

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="Show" name="projectFilter" for="tsFilter" class="sm:w-72">
            <select wire:model.live="projectFilter" id="tsFilter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="">{{ $retainers->isEmpty() ? 'Every project' : 'Every project and retainer' }}</option>
                @foreach ($allProjects as $project)
                    <option value="{{ $project->id }}">{{ $project->reference() }} · {{ $project->name }}</option>
                @endforeach
                @include('livewire.retainers.partials.options')
            </select>
        </x-ui.field>
    </div>

    <x-ui.error :messages="$errors->get('timesheet')" class="mb-3" />
    @if ($entries->isEmpty())
        <x-ui.empty-state title="No hours logged here" description="Log the hours worked on a project, and on which milestone if you like." />
    @else
        <x-ui.table :headers="$manages ? ['Day', 'Who', 'Project', 'Hours', 'Cost', ''] : ['Day', 'Who', 'Project', 'Hours', '']" data-timesheets>
            @foreach ($entries as $entry)
                <tr wire:key="timesheet-{{ $entry->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $entry->worked_on->format('d M Y') }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $entry->employee?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $entry->project?->name ?? $entry->retainer?->name }}<span class="block text-xs text-ink-faint">{{ $entry->retainer_id !== null ? 'Retainer' : (implode(' · ', array_filter([$entry->milestone?->title, $entry->task?->title])) ?: 'The project as a whole') }}{{ $entry->note ? ' · '.$entry->note : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ rtrim(rtrim(number_format((float) $entry->hours, 2), '0'), '.') }}</td>
                    @if ($manages)
                        <td class="px-4 py-2.5 text-sm text-ink-muted">Rs {{ number_format($entry->cost(), 2) }}<span class="block text-xs text-ink-faint">at Rs {{ number_format((float) $entry->hourly_cost, 2) }} an hour</span></td>
                    @endif
                    <td class="px-4 py-2.5 text-right text-sm">
                        @if ($entry->project_hour_bill_id !== null)
                            <span class="text-xs text-ink-faint">Billed</span>
                        @elseif (Timesheets::isOpen($entry))
                            <x-ui.button size="sm" variant="danger-ghost" wire:click="remove({{ $entry->id }})" confirm="Remove these hours?">Remove</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    @if ($manages && $employees->isNotEmpty())
        <x-ui.card title="What an hour costs" description="Worked out from the salary (a monthly salary over 208 hours, a daily wage over 8) unless you set it. Hours already logged keep the cost they were logged at." class="mt-6" data-hour-costs>
            <div class="space-y-2">
                @foreach ($employees as $employee)
                    <form wire:submit="saveHourCost({{ $employee->id }})" class="flex flex-wrap items-center gap-3" wire:key="hour-cost-{{ $employee->id }}">
                        <span class="w-40 text-sm text-ink">{{ $employee->name }}</span>
                        <span class="w-56 text-xs text-ink-faint">Now Rs {{ number_format(\App\Actions\Timesheets::hourCost($employee), 2) }} an hour{{ $employee->hourly_cost === null ? ', from the salary' : '' }}</span>
                        <x-ui.input wire:model="hourCosts.{{ $employee->id }}" type="number" min="0" step="0.01" class="w-32" aria-label="Hour cost for {{ $employee->name }}" placeholder="From salary" />
                        <x-ui.button type="submit" size="sm" variant="secondary">Save</x-ui.button>
                    </form>
                @endforeach
                <x-ui.error :messages="$errors->get('hourlyCost')" />
            </div>
        </x-ui.card>
    @endif
</div>
