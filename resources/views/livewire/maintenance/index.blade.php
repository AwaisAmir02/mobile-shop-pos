<?php

use App\Actions\MaintenanceJobs;
use App\Actions\MaintenancePlans;
use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceKind;
use App\Livewire\Concerns\Toasts;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePlan;
use App\Models\WorkCentre;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** What maintenance is due: each schedule, how soon by days or units, and a job started from it or for a breakdown. */
new #[Layout('layouts.app')] #[Title('Maintenance')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $workCentreId = '';
    public string $name = '';
    public string $everyDays = '';
    public string $everyUnits = '';
    public string $lastDoneOn = '';
    public string $note = '';

    public string $breakdownCentreId = '';
    public string $problem = '';
    public string $reportedOn = '';
    public string $downFrom = '';

    public function openForm(?int $id = null): void
    {
        $plan = $id !== null ? MaintenancePlan::findOrFail($id) : null;
        $this->editingId = $plan?->id;
        $this->workCentreId = (string) $plan?->work_centre_id;
        $this->name = (string) $plan?->name;
        $this->everyDays = (string) $plan?->every_days;
        $this->everyUnits = $plan?->every_units ? rtrim(rtrim(number_format($plan->every_units, 3, '.', ''), '0'), '.') : '';
        $this->lastDoneOn = $plan?->last_done_on->toDateString() ?? BatchExpiry::today();
        $this->note = (string) $plan?->note;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'plan-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $plan = $this->editingId !== null ? MaintenancePlan::findOrFail($this->editingId) : null;
        MaintenancePlans::save(Auth::user()->shop_id, $plan, [
            'workCentreId' => $this->workCentreId, 'name' => $this->name, 'everyDays' => $this->everyDays, 'everyUnits' => $this->everyUnits,
            'lastDoneOn' => $this->lastDoneOn, 'note' => $this->note,
        ]);
        $this->dispatch('close-modal', name: 'plan-form');
        $this->toastSuccess($plan ? 'Saved.' : 'Schedule added.');
    }

    public function remove(int $id): void
    {
        MaintenancePlans::archive(MaintenancePlan::findOrFail($id));
        $this->toastSuccess('Schedule removed.');
    }

    public function start(int $planId): void
    {
        $plan = MaintenancePlan::findOrFail($planId);
        $job = MaintenanceJobs::open(Auth::user()->shop_id, ['planId' => $plan->id, 'reportedOn' => BatchExpiry::today()], Auth::id());
        $this->redirectRoute('maintenance.job', ['job' => $job->id], navigate: true);
    }

    public function openBreakdown(): void
    {
        $this->reset('breakdownCentreId', 'problem');
        $this->reportedOn = $this->downFrom = BatchExpiry::today();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'breakdown-form');
    }

    public function reportBreakdown(): void
    {
        $this->resetErrorBag();
        $job = MaintenanceJobs::open(Auth::user()->shop_id, [
            'workCentreId' => $this->breakdownCentreId, 'kind' => MaintenanceKind::Breakdown->value, 'problem' => $this->problem,
            'reportedOn' => $this->reportedOn, 'downFrom' => $this->downFrom,
        ], Auth::id());
        $this->redirectRoute('maintenance.job', ['job' => $job->id], navigate: true);
    }

    public function with(): array
    {
        return [
            'rows' => MaintenancePlans::due(Auth::user()->shop),
            'centres' => WorkCentre::query()->active()->orderBy('code')->get(['id', 'code', 'name']),
            'openJobs' => MaintenanceJob::query()->where('status', MaintenanceJobStatus::Open->value)->count(),
            'states' => ['overdue' => ['Due now', 'danger'], 'soon' => ['Due soon', 'warning'], 'ok' => ['On track', 'success']],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Planned work on your machines, and breakdowns as they happen">Maintenance</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="maintenance" label="Maintenance sections" />

    @if ($centres->isEmpty())
        <x-ui.empty-state title="Add your machines first" description="Maintenance is planned per machine or line. Add them on Work Centres, then set what is done on each and how often." />
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-ink-muted">
                @if ($openJobs > 0)
                    <a href="{{ route('maintenance.jobs') }}" wire:navigate class="font-semibold text-link">{{ $openJobs }} open {{ $openJobs === 1 ? 'job' : 'jobs' }}</a>
                @else
                    No open jobs.
                @endif
            </p>
            <div class="flex flex-wrap gap-2">
                <x-ui.button variant="secondary" wire:click="openBreakdown" data-report-breakdown>Report a breakdown</x-ui.button>
                <x-ui.button wire:click="openForm" data-new-schedule>New schedule</x-ui.button>
            </div>
        </div>

        @if ($rows->isEmpty())
            <x-ui.empty-state title="No schedules yet" description="Say what is done on a machine and how often: every so many days, every so many units made, or whichever comes first." />
        @else
            <x-ui.table stack :headers="['Machine', 'Task', 'Next', 'Status', '']" data-schedules>
                @foreach ($rows as $row)
                    <tr wire:key="plan-{{ $row['plan']->id }}" data-state="{{ $row['state'] }}">
                        <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['plan']->workCentre?->code }}<span class="block text-xs font-normal text-ink-faint">{{ $row['plan']->workCentre?->name }}</span></td>
                        <td data-label="Task" class="px-4 py-2.5 text-sm text-ink">{{ $row['plan']->name }}<span class="block text-xs text-ink-faint">{{ $row['plan']->interval() }} · last {{ $row['plan']->last_done_on->format('d M Y') }}</span></td>
                        <td data-label="Next" class="px-4 py-2.5 text-sm text-ink-muted">
                            @if ($row['nextOn'])
                                <span class="block">{{ \Illuminate\Support\Carbon::parse($row['nextOn'])->format('d M Y') }} ({{ $row['daysLeft'] < 0 ? abs($row['daysLeft']).' days late' : ($row['daysLeft'] === 0 ? 'today' : 'in '.$row['daysLeft'].' days') }})</span>
                            @endif
                            @if ($row['unitsLeft'] !== null)
                                <span class="block">{{ $row['unitsLeft'] <= 0 ? rtrim(rtrim(number_format(-$row['unitsLeft'], 3), '0'), '.').' units over' : rtrim(rtrim(number_format($row['unitsLeft'], 3), '0'), '.').' units to go' }}</span>
                            @endif
                        </td>
                        <td data-label="Status" class="px-4 py-2.5 text-sm">
                            @if ($row['job'])
                                <a href="{{ route('maintenance.job', $row['job']) }}" wire:navigate class="font-semibold text-link">{{ $row['job']->reference() }} open</a>
                            @else
                                <x-ui.badge :variant="$states[$row['state']][1]">{{ $states[$row['state']][0] }}</x-ui.badge>
                            @endif
                        </td>
                        <td class="ui-cell-actions px-4 py-2.5 text-right text-sm whitespace-nowrap">
                            @unless ($row['job'])
                                <x-ui.button size="sm" variant="secondary" wire:click="start({{ $row['plan']->id }})" data-start-job>Start job</x-ui.button>
                            @endunless
                            <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $row['plan']->id }})">Edit</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="remove({{ $row['plan']->id }})" confirm="Remove this schedule? Its past jobs stay.">Remove</x-ui.button>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @endif

    <x-ui.modal name="plan-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-plan-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit schedule' : 'New schedule' }}</h2>
            <x-ui.field label="Machine" name="workCentreId" for="planCentre">
                <select wire:model="workCentreId" id="planCentre" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($centres as $centre)
                        <option value="{{ $centre->id }}">{{ $centre->code }} · {{ $centre->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Task" name="name" for="planName" help="Like Oil change or Blade check"><x-ui.input wire:model="name" id="planName" maxlength="100" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Every how many days" name="everyDays" for="planDays"><x-ui.input wire:model="everyDays" id="planDays" type="number" min="1" step="1" /></x-ui.field>
                <x-ui.field label="Or units made" name="everyUnits" for="planUnits" help="Counted from production runs through it"><x-ui.input wire:model="everyUnits" id="planUnits" type="number" min="0" step="any" /></x-ui.field>
            </div>
            <x-ui.field label="Last done on" name="lastDoneOn" for="planLast"><x-ui.input wire:model="lastDoneOn" id="planLast" type="date" /></x-ui.field>
            <x-ui.field label="Note" name="note" for="planNote" help="Optional"><x-ui.input wire:model="note" id="planNote" maxlength="255" /></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'plan-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="breakdown-form" max-width="lg">
        <form wire:submit="reportBreakdown" class="space-y-4 p-6" data-breakdown-form>
            <h2 class="text-lg font-bold text-ink">Report a breakdown</h2>
            <x-ui.field label="Machine" name="workCentreId" for="breakdownCentre">
                <select wire:model="breakdownCentreId" id="breakdownCentre" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($centres as $centre)
                        <option value="{{ $centre->id }}">{{ $centre->code }} · {{ $centre->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="What went wrong" name="problem" for="breakdownProblem"><x-ui.input wire:model="problem" id="breakdownProblem" maxlength="500" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Reported on" name="reportedOn" for="breakdownReported"><x-ui.input wire:model="reportedOn" id="breakdownReported" type="date" /></x-ui.field>
                <x-ui.field label="Down from" name="downFrom" for="breakdownDown" help="Blank if it still runs"><x-ui.input wire:model="downFrom" id="breakdownDown" type="date" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'breakdown-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Open a job</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
