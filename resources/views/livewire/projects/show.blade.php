<?php

use App\Actions\Deliverables;
use App\Actions\ProjectHours;
use App\Actions\Projects;
use App\Actions\Timesheets;
use App\Enums\CompanyTool;
use App\Enums\TaskStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Support\BatchExpiry;
use App\Support\ProjectScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One project (Company group P1): its milestones, billing each as its own
 * invoice when it is reached, what has been billed and is still owed on
 * those invoices, who is on its team, and closing the project. Amounts and
 * everything that changes the project need Sales access; what staff time
 * cost, and so the profit, needs Payroll access (App\Support\ProjectScope).
 */
new #[Layout('layouts.app')] #[Title('Project')] class extends Component
{
    use Toasts;

    public Project $project;

    /** @var list<array{id: int|string, title: string, amount: string, due_on: string}> */
    public array $unbilled = [];

    /** @var list<string> staff record ids */
    public array $team = [];

    // Company group P2: a foreign project's milestone is billed at the rate on the day.
    public string $billRate = '';

    // Hours billed at an hourly rate, beside the milestones.
    public string $hourlyRate = '';

    /** @var list<string> timesheet ids ticked to bill */
    public array $hourIds = [];

    public function editHourlyRate(): void
    {
        $this->needsMoney();
        $this->hourlyRate = $this->project->hourly_rate !== null ? (string) (0 + $this->project->hourly_rate) : '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-rate');
    }

    public function saveHourlyRate(): void
    {
        $this->needsMoney();
        $this->resetErrorBag();
        ProjectHours::setRate($this->project, $this->hourlyRate);
        $this->dispatch('close-modal', name: 'project-rate');
        $this->toastSuccess($this->project->hourly_rate !== null ? 'Hourly rate saved.' : 'Hours are no longer billed on this project.');
    }

    public function openHours(): void
    {
        $this->needsMoney();
        $this->hourIds = ProjectHours::open($this->project)->orderBy('worked_on')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-hours');
    }

    public function billHours(): void
    {
        $this->needsMoney();
        $this->resetErrorBag();
        $sale = ProjectHours::bill($this->project, $this->hourIds, Auth::id(), $this->project->currency !== null ? $this->billRate : null);
        $this->dispatch('close-modal', name: 'project-hours');
        $this->dispatch('project-changed');
        $this->toastSuccess('Billed as '.$sale->invoiceNumber().'.');
    }

    /** The ticked hours are let go: never billed, still part of what the project cost. */
    public function letHoursGo(): void
    {
        $this->needsMoney();
        $this->resetErrorBag();
        ProjectHours::setChargeable($this->project, $this->hourIds, false);
        $this->hourIds = [];
        $this->toastSuccess('Those hours won\'t be charged.');
    }

    public function putHoursBack(int $entryId): void
    {
        $this->needsMoney();
        ProjectHours::setChargeable($this->project, [$entryId], true);
        $this->hourIds[] = (string) $entryId;
    }

    /** Every request: a role limited to its own projects may have left the team since the page opened. */
    public function booted(): void
    {
        abort_unless(ProjectScope::allows(Auth::user(), $this->project), 404);
    }

    protected function needsMoney(): void
    {
        abort_unless(ProjectScope::seesMoney(Auth::user()), 403);
    }

    public function mount(Project $project): void
    {
        $this->project = $project;
        $this->billRate = $project->exchange_rate !== null ? rtrim(rtrim((string) $project->exchange_rate, '0'), '.') : '';
    }

    public function editTeam(): void
    {
        $this->needsMoney();
        $this->team = $this->project->members()->pluck('employees.id')->map(fn ($id) => (string) $id)->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-team');
    }

    public function saveTeam(): void
    {
        $this->needsMoney();
        Projects::setTeam($this->project, $this->team);
        $this->dispatch('close-modal', name: 'project-team');
        $this->toastSuccess('Team saved.');
    }

    public function bill(int $milestoneId): void
    {
        $this->needsMoney();

        try {
            $sale = Projects::billMilestone(ProjectMilestone::where('project_id', $this->project->id)->findOrFail($milestoneId), Auth::id(), $this->project->currency !== null ? $this->billRate : null);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('project-changed');
        $this->toastSuccess('Billed as '.$sale->invoiceNumber().'.');
    }

    public function editMilestones(): void
    {
        $this->needsMoney();
        $this->unbilled = $this->project->milestones()->whereNull('sale_id')->get()
            ->map(fn (ProjectMilestone $m) => ['id' => $m->id, 'title' => $m->title, 'amount' => (string) (0 + $m->amount), 'due_on' => (string) $m->due_on?->toDateString()])->all();
        $this->addMilestone();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-milestones');
    }

    public function addMilestone(): void
    {
        $this->unbilled[] = ['id' => '', 'title' => '', 'amount' => '', 'due_on' => ''];
    }

    public function saveMilestones(): void
    {
        $this->needsMoney();

        try {
            Projects::saveMilestones($this->project, $this->unbilled);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'project-milestones');
        $this->dispatch('project-changed');
        $this->toastSuccess('Milestones saved.');
    }

    /** What was handed over or approved in the Deliverables part of the page changes what can be billed. */
    #[On('deliverables-changed')]
    public function refreshMilestones(): void {}

    /** Bill milestones only once the client approves them, or whenever you like. */
    public function requireApproval(bool $required): void
    {
        abort_unless(Auth::user()->shop->usesTool(CompanyTool::Deliverables), 404);
        $this->close(fn () => Deliverables::setApprovalRequired($this->project, $required), $required ? 'Milestones are billed only once the client approves them.' : 'Milestones can be billed without the client\'s approval.');
    }

    /** A milestone with nothing handed over on it: the client said yes to it as it is. */
    public function approveMilestone(int $milestoneId): void
    {
        abort_unless(Auth::user()->shop->usesTool(CompanyTool::Deliverables), 404);
        $this->close(fn () => Deliverables::approveMilestone(ProjectMilestone::where('project_id', $this->project->id)->findOrFail($milestoneId), $this->project->customer->name, Auth::id()), 'Ready to bill.');
    }

    public function complete(): void
    {
        $this->close(fn () => Projects::complete($this->project), 'Marked as completed.');
    }

    public function cancelProject(): void
    {
        $this->close(fn () => Projects::cancel($this->project, 'Cancelled from the project page'), 'Cancelled.');
    }

    protected function close(\Closure $action, string $done): void
    {
        $this->needsMoney();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->project->refresh();
        $this->dispatch('project-changed');
        $this->toastSuccess($done);
    }

    public function with(): array
    {
        $money = ProjectScope::seesMoney(Auth::user());
        $handsOver = Auth::user()->shop->usesTool(CompanyTool::Deliverables);
        $byTheHour = $money && $this->project->hourly_rate !== null;

        return [
            'handsOver' => $handsOver,
            'needsApproval' => $handsOver && $this->project->client_approval_required,
            'money' => $money,
            'costs' => $money && ProjectScope::seesCosts(Auth::user()),
            'milestones' => $this->project->milestones()->with(['sale', 'deliverables'])->get(),
            'hourBills' => $money ? $this->project->hourBills()->with('sale')->get() : collect(),
            'openHours' => $byTheHour ? ProjectHours::open($this->project)->with(['employee', 'task'])->orderBy('worked_on')->orderBy('id')->get() : collect(),
            'freeHours' => $byTheHour ? ProjectHours::open($this->project, false)->with(['employee', 'task'])->orderBy('worked_on')->orderBy('id')->get() : collect(),
            'figures' => $money ? Projects::figures($this->project) : null,
            'collected' => $money ? Projects::collected($this->project) : null,
            'profit' => $money ? Projects::profit($this->project) : null,
            'members' => $this->project->members()->get(),
            'tasks' => Auth::user()->shop->usesTool(CompanyTool::Tasks)
                ? $this->project->tasks()->selectRaw(
                    'count(*) as total, coalesce(sum(status = ?), 0) as done, coalesce(sum(status <> ? and due_on < ?), 0) as late',
                    [TaskStatus::Done->value, TaskStatus::Done->value, BatchExpiry::today()],
                )->toBase()->first()
                : null,
            'staff' => $money ? Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'designation']) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('projects.index') }}" back-label="Projects" subtitle="{{ $project->reference() }} · {{ $project->customer?->business_name ?: $project->customer?->name }} · {{ $project->status->label() }}">{{ $project->name }}</x-ui.page-header>
    </x-slot>

    @if ($project->isActive() && $money)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button variant="secondary" wire:click="editTeam">Team</x-ui.button>
            <x-ui.button variant="secondary" wire:click="editMilestones">Change milestones</x-ui.button>
            <x-ui.button variant="secondary" wire:click="complete" confirm="Mark {{ $project->name }} as completed? Milestones and hours not billed by then stay unbilled.">Completed</x-ui.button>
            <x-ui.button variant="ghost" wire:click="cancelProject" confirm="Cancel {{ $project->name }}? Invoices already made stay; cancel them on their own if they shouldn't stand.">Cancel project</x-ui.button>
        </div>
    @endif

    @if ($money)
        <x-ui.stat-row>
            <x-ui.stat label="Project value" :value="$project->money($figures['value'])" tone="brand" />
            <x-ui.stat label="Billed" :value="$project->money($figures['billed'])" :sub="$project->money($figures['unbilled']).' still to bill'.($collected['tax'] > 0 ? ' · before sales tax' : '')" />
            <x-ui.stat label="Received" :value="$project->money($collected['received'])" :sub="implode(' · ', array_filter(['of '.$project->money($collected['invoiced']).' invoiced'.($collected['tax'] > 0 ? ' with sales tax' : ''), $collected['withheld'] > 0 ? $project->money($collected['withheld']).' tax withheld' : null]))" />
            <x-ui.stat label="Owed on its invoices" :value="$project->money($figures['due'])" />
        </x-ui.stat-row>
    @endif

    <p class="mb-3 mt-4 text-sm text-ink-muted" data-project-team><span class="font-semibold text-ink">Team:</span> {{ $members->isEmpty() ? 'nobody yet' : $members->pluck('name')->implode(', ') }}</p>
    @if ($tasks)
        <p class="mb-3 text-sm text-ink-muted" data-project-tasks><span class="font-semibold text-ink">Tasks:</span> {{ $tasks->total == 0 ? 'none yet' : $tasks->done.' of '.$tasks->total.' done'.($tasks->late > 0 ? ', '.$tasks->late.' late' : '') }} · <a href="{{ route('tasks.index', ['project' => $project->id, 'view' => 'board']) }}" wire:navigate class="font-semibold text-link hover:underline">Open the board</a></p>
    @endif

    @if ($handsOver && $money && $project->isActive())
        <p class="mb-3 flex flex-wrap items-center gap-x-1 text-sm text-ink-muted" data-approval-required="{{ $needsApproval ? 1 : 0 }}"><span class="font-semibold text-ink">Billing:</span> {{ $needsApproval ? 'only milestones the client approved' : 'any milestone, any time' }} ·
            <button type="button" wire:click="requireApproval({{ $needsApproval ? 'false' : 'true' }})" class="font-semibold text-link hover:underline">{{ $needsApproval ? 'Don’t wait for approval' : 'Wait for the client’s approval' }}</button></p>
    @endif

    @if ($money && $project->currency && $project->isActive())
        <div class="mb-3 mt-4 flex flex-wrap items-end gap-3" data-bill-rate>
            <x-ui.field label="Today's rate" name="billRate" for="billRate" :help="'Rupees for 1 '.$project->currency->value.': the next bill is booked at this'" class="sm:w-64">
                <x-ui.input wire:model="billRate" id="billRate" type="number" min="0" step="0.0001" />
            </x-ui.field>
        </div>
        <x-ui.error :messages="$errors->get('exchangeRate')" class="mb-2" />
    @endif

    @if ($milestones->isNotEmpty() || $hourBills->isNotEmpty())
    <x-ui.table stack :headers="$money ? ['Milestone', 'Due', 'Amount', 'Invoice', ''] : ['Milestone', 'Due']" data-milestones>
        @foreach ($milestones as $milestone)
            <tr wire:key="milestone-{{ $milestone->id }}">
                <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">{{ $milestone->title }}
                    @if ($needsApproval && ! $milestone->isBilled())
                        <span class="mt-0.5 block" data-milestone-ready="{{ Deliverables::isReady($milestone) ? 1 : 0 }}"><x-ui.badge :variant="Deliverables::isReady($milestone) ? 'success' : 'neutral'">{{ Deliverables::isReady($milestone) ? 'Ready to bill' : 'Waiting for approval' }}</x-ui.badge></span>
                    @endif
                </td>
                <td data-label="Due" class="px-4 py-2.5 text-sm text-ink-muted">{{ $milestone->due_on?->format('d M Y') ?? '—' }}</td>
                @if ($money)
                <td data-label="Amount" class="px-4 py-2.5 text-sm text-ink">{{ $project->money($milestone->amount) }}</td>
                <td data-label="Invoice" class="px-4 py-2.5 text-sm">
                    @if ($milestone->sale)
                        <a href="{{ route('sales.show', $milestone->sale) }}" class="font-semibold text-link">{{ $milestone->sale->invoiceNumber() }}</a>
                        <span class="block text-xs text-ink-faint">{{ $milestone->sale->amountDue() > 0 ? ($milestone->sale->currency ? $milestone->sale->currency->format(\App\Actions\ForeignPayments::foreignDue($milestone->sale)) : 'Rs '.number_format($milestone->sale->amountDue(), 2)).' due' : 'Paid' }}</span>
                    @else
                        <span class="text-ink-faint">Not billed</span>
                    @endif
                </td>
                <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                    @if (! $milestone->isBilled() && $project->isActive() && $needsApproval && ! Deliverables::isReady($milestone))
                        @if ($milestone->deliverables->isEmpty())
                            <x-ui.button size="sm" variant="secondary" wire:click="approveMilestone({{ $milestone->id }})" confirm="Has {{ $project->customer?->name }} approved {{ $milestone->title }}? It can be billed after this." data-approve-milestone="{{ $milestone->id }}">Client approved</x-ui.button>
                        @endif
                    @elseif (! $milestone->isBilled() && $project->isActive())
                        <x-ui.button size="sm" wire:click="bill({{ $milestone->id }})" confirm="Bill {{ $project->money($milestone->amount) }} for {{ $milestone->title }}?" data-bill-milestone="{{ $milestone->id }}">Bill</x-ui.button>
                    @endif
                </td>
                @endif
            </tr>
        @endforeach
        @foreach ($hourBills as $bill)
            <tr wire:key="hour-bill-{{ $bill->id }}" data-hour-bill>
                <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">{{ Timesheets::format($bill->hours) }} hours at {{ $project->money($bill->rate) }}</td>
                <td data-label="Due" class="px-4 py-2.5 text-sm text-ink-muted">—</td>
                <td data-label="Amount" class="px-4 py-2.5 text-sm text-ink">{{ $project->money($bill->amount) }}</td>
                <td data-label="Invoice" class="px-4 py-2.5 text-sm">
                    <a href="{{ route('sales.show', $bill->sale) }}" class="font-semibold text-link">{{ $bill->sale->invoiceNumber() }}</a>
                    <span class="block text-xs text-ink-faint">{{ $bill->sale->amountDue() > 0 ? $project->money($project->currency ? \App\Actions\ForeignPayments::foreignDue($bill->sale) : $bill->sale->amountDue()).' due' : 'Paid' }}</span>
                </td>
                <td class="ui-cell-actions px-4 py-2.5"></td>
            </tr>
        @endforeach
    </x-ui.table>
    @endif

    @if ($money && ($project->isActive() || $openHours->isNotEmpty()))
        <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface px-4 py-3" data-hourly="{{ $project->hourly_rate !== null ? 1 : 0 }}">
            <p class="text-sm text-ink-muted"><span class="font-semibold text-ink">Hourly billing:</span>
                @if ($project->hourly_rate === null)
                    off. Hours only count as cost.
                @else
                    {{ $project->money($project->hourly_rate) }} an hour · {{ $openHours->isEmpty() ? 'nothing to bill' : Timesheets::format($openHours->sum('hours')).' hours to bill, '.$project->money(round($openHours->sum('hours') * $project->hourly_rate, 2)) }}
                @endif
                @if ($project->isActive()) · <button type="button" wire:click="editHourlyRate" class="font-semibold text-link hover:underline">{{ $project->hourly_rate === null ? 'Set an hourly rate' : 'Change' }}</button>@endif
            </p>
            @if ($project->isActive() && ($openHours->isNotEmpty() || $freeHours->isNotEmpty()))
                <x-ui.button size="sm" wire:click="openHours" data-bill-hours>Bill hours</x-ui.button>
            @endif
        </div>
    @endif

    @if ($money)
    <p class="mt-3 text-xs text-ink-faint">{{ $project->currency ? 'Each milestone is billed as its own invoice in '.$project->currency->value.', booked in rupees at the rate above, with no sales tax (an export of services). A payment in '.$project->currency->value.' on the invoice keeps the rupee difference as an exchange gain or loss.' : 'Each milestone is billed as its own invoice with your sales tax, and paid like any invoice.' }} Cancelling the invoice lets you bill the milestone, or its hours, again.</p>
    @endif

    @if ($handsOver)
        <livewire:projects.deliverables :project="$project" wire:key="deliverables" />
    @endif

    @if ($money)
    <x-ui.card :title="$costs ? 'Profit' : 'Billed & hours'" :description="$costs ? 'What it billed (in rupees, before sales tax), less staff time at each hour\'s cost and the expenses tagged to it.' : 'What it billed (in rupees, before sales tax), the hours logged and the expenses tagged to it. What staff time cost, and the profit, show to people with Payroll access.'" class="mt-6" data-project-profit>
        <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-5">
            <div><dt class="text-ink-faint">Billed</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['billed'], 2) }}</dd></div>
            @if ($profit['exchange'] != 0)
                <div><dt class="text-ink-faint">Exchange {{ $profit['exchange'] > 0 ? 'gain' : 'loss' }}</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['exchange'], 2) }}</dd></div>
            @endif
            @if ($costs)
                <div data-staff-cost><dt class="text-ink-faint">Staff time</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['labour'], 2) }}<span class="block text-xs font-normal text-ink-faint">{{ rtrim(rtrim(number_format($profit['hours'], 2), '0'), '.') }} hours</span></dd></div>
            @else
                <div><dt class="text-ink-faint">Hours</dt><dd class="font-semibold tabular-nums text-ink">{{ rtrim(rtrim(number_format($profit['hours'], 2), '0'), '.') }}</dd></div>
            @endif
            <div><dt class="text-ink-faint">Expenses</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['expenses'], 2) }}</dd></div>
            @if ($costs)
                <div><dt class="text-ink-faint">Profit</dt><dd class="font-bold tabular-nums {{ $profit['profit'] < 0 ? 'text-danger' : 'text-ink' }}">Rs {{ number_format($profit['profit'], 2) }}@if ($profit['margin'] !== null)<span class="block text-xs font-normal text-ink-faint">{{ $profit['margin'] }}% margin</span>@endif</dd></div>
            @endif
        </dl>
        @if ($profit['byEmployee'] !== [])
            <x-ui.table :headers="$costs ? ['Staff', 'Hours', 'Cost'] : ['Staff', 'Hours']" class="mt-4" data-project-hours>
                @foreach ($profit['byEmployee'] as $row)
                    <tr wire:key="hours-{{ $loop->index }}">
                        <td class="px-4 py-2 text-sm text-ink">{{ $row['name'] }}</td>
                        <td class="px-4 py-2 text-sm text-ink-muted">{{ rtrim(rtrim(number_format($row['hours'], 2), '0'), '.') }}</td>
                        @if ($costs)
                            <td class="px-4 py-2 text-sm text-ink-muted">Rs {{ number_format($row['cost'], 2) }}</td>
                        @endif
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        <p class="mt-3 text-sm"><a href="{{ route('timesheets.index', ['project' => $project->id]) }}" wire:navigate class="font-semibold text-link hover:underline">Timesheets for this project</a></p>
    </x-ui.card>
    @else
        <p class="mt-3 text-sm"><a href="{{ route('timesheets.index', ['project' => $project->id]) }}" wire:navigate class="font-semibold text-link hover:underline">Timesheets for this project</a></p>
    @endif

    @if ($money)
    <x-ui.modal name="project-team" max-width="md">
        <form wire:submit="saveTeam" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Who works on it</h2>
            <p class="text-sm text-ink-muted">A role set to “Only their own projects” sees the projects its people are ticked on here.</p>
            <div class="max-h-80 space-y-2 overflow-y-auto">
                {{-- Someone who has left stays listed while they are on it. --}}
                @forelse ($staff->concat($members->whereNotIn('id', $staff->pluck('id'))) as $person)
                    <x-ui.checkbox wire:model="team" value="{{ $person->id }}" :label="$person->name.($person->designation ? ' · '.$person->designation : '')" wire:key="team-{{ $person->id }}" />
                @empty
                    <p class="text-sm text-ink-faint">No staff yet. Add them under Staff.</p>
                @endforelse
            </div>
            <x-ui.error :messages="$errors->get('team')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'project-team' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="project-rate" max-width="sm">
        <form wire:submit="saveHourlyRate" class="space-y-4 p-6" data-rate-form>
            <h2 class="text-lg font-bold text-ink">Hourly rate</h2>
            <p class="text-sm text-ink-muted">Hours logged on the project can then be billed. Hours on a milestone are part of its price and stay out.</p>
            <x-ui.field :label="'An hour bills ('.($project->currency?->value ?? 'Rs').')'" name="hourlyRate" for="hourlyRate" help="Blank: hours aren't billed"><x-ui.input wire:model="hourlyRate" id="hourlyRate" type="number" min="0" step="0.01" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'project-rate' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="project-hours" max-width="lg">
        <form wire:submit="billHours" class="space-y-4 p-6" data-hours-form>
            <h2 class="text-lg font-bold text-ink">Bill hours</h2>
            <p class="text-sm text-ink-muted">The hours ticked go on one invoice at {{ $project->money($project->hourly_rate) }} an hour. Hours on a milestone aren't here.</p>
            <div class="max-h-80 space-y-2 overflow-y-auto">
                @forelse ($openHours as $entry)
                    <x-ui.checkbox wire:model.live="hourIds" value="{{ $entry->id }}" :label="$entry->worked_on->format('d M').' · '.($entry->employee?->name ?? 'Former staff').' · '.Timesheets::format($entry->hours).' h'.(($about = $entry->note ?: $entry->task?->title) ? ' · '.$about : '')" wire:key="hours-{{ $entry->id }}" />
                @empty
                    <p class="text-sm text-ink-faint">No hours waiting to be billed.</p>
                @endforelse
            </div>
            @if ($freeHours->isNotEmpty())
                <details class="text-sm text-ink-muted">
                    <summary class="cursor-pointer font-semibold text-ink">Not charged ({{ Timesheets::format($freeHours->sum('hours')) }} h)</summary>
                    <ul class="mt-2 space-y-1">
                        @foreach ($freeHours as $entry)
                            <li wire:key="free-{{ $entry->id }}" class="flex items-center justify-between gap-3"><span class="min-w-0 break-words">{{ $entry->worked_on->format('d M') }} · {{ $entry->employee?->name ?? 'Former staff' }} · {{ Timesheets::format($entry->hours) }} h{{ $entry->note ? ' · '.$entry->note : '' }}</span><x-ui.button size="sm" variant="ghost" wire:click="putHoursBack({{ $entry->id }})">Put back</x-ui.button></li>
                        @endforeach
                    </ul>
                </details>
            @endif
            <x-ui.error :messages="array_merge($errors->get('entries'), $errors->get('exchangeRate'))" />
            @php($ticked = round((float) $openHours->whereIn('id', array_map('intval', $hourIds))->sum('hours'), 2))
            <p class="text-sm font-semibold text-ink" data-hours-total>{{ Timesheets::format($ticked) }} hours, {{ $project->money(round($ticked * (float) $project->hourly_rate, 2)) }}</p>
            <div class="flex flex-wrap justify-end gap-3"><x-ui.button type="button" variant="secondary" wire:click="letHoursGo">Don't charge these</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="billHours">Bill hours</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="project-milestones" max-width="2xl">
        <form wire:submit="saveMilestones" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Milestones not billed yet</h2>
            <p class="text-sm text-ink-muted">Billed milestones stay as they were billed. Clear a line to remove it; hours logged on it stay on the project.</p>
            @foreach ($unbilled as $i => $row)
                <div class="grid grid-cols-12 gap-2" wire:key="um-{{ $i }}">
                    <x-ui.input wire:model="unbilled.{{ $i }}.title" class="col-span-6" aria-label="Milestone" />
                    <x-ui.input wire:model="unbilled.{{ $i }}.amount" class="col-span-3" type="number" min="0" step="0.01" aria-label="Amount" />
                    <x-ui.input wire:model="unbilled.{{ $i }}.due_on" class="col-span-3" type="date" aria-label="Due" />
                    <x-ui.error class="col-span-12" :messages="array_merge($errors->get('milestones.'.$i.'.title'), $errors->get('milestones.'.$i.'.amount'))" />
                </div>
            @endforeach
            <x-ui.button size="sm" variant="ghost" wire:click="addMilestone">Add a milestone</x-ui.button>
            <x-ui.error :messages="$errors->get('milestone')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'project-milestones' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
    @endif
</div>
