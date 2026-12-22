<?php

use App\Enums\MaintenanceJobStatus;
use App\Models\MaintenanceJob;
use App\Models\WorkCentre;
use App\Support\BatchExpiry;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Maintenance jobs: open and done, by machine, with the days each machine was down and the parts used. */
new #[Layout('layouts.app')] #[Title('Maintenance Jobs')] class extends Component
{
    use WithPagination;

    public const SHOWS = ['open' => 'Open', 'done' => 'Done', 'all' => 'All'];

    #[Url]
    public string $show = 'open';

    #[Url]
    public string $centreId = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $show = array_key_exists($this->show, self::SHOWS) ? $this->show : 'open';
        $jobs = MaintenanceJob::query()->with('workCentre')
            ->when($show !== 'all', fn ($q) => $q->where('status', $show === 'open' ? MaintenanceJobStatus::Open->value : MaintenanceJobStatus::Done->value))
            ->when(is_numeric($this->centreId), fn ($q) => $q->where('work_centre_id', (int) $this->centreId))
            ->latest('id')->paginate(50);
        $today = BatchExpiry::today();

        return [
            'shows' => self::SHOWS,
            'jobs' => $jobs,
            'downDays' => $jobs->getCollection()->mapWithKeys(fn (MaintenanceJob $job) => [
                $job->id => $job->down_from ? (int) $job->down_from->diffInDays($job->downUntil($today)) + 1 : 0,
            ])->all(),
            'centres' => WorkCentre::query()->orderBy('code')->get(['id', 'code']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Work done on your machines, planned and breakdowns">Maintenance Jobs</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="maintenance" label="Maintenance sections" />

    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <x-ui.segmented class="w-full sm:w-72" name="show" wire:model.live="show" :options="$shows" label="Show" />
        <div class="w-full sm:w-48">
            <select wire:model.live="centreId" aria-label="Machine" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="">Every machine</option>
                @foreach ($centres as $centre)
                    <option value="{{ $centre->id }}">{{ $centre->code }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @if ($jobs->isEmpty())
        <x-ui.empty-state title="No jobs here" description="Start a job from a schedule on Due, or report a breakdown there." />
    @else
        <x-ui.table stack :headers="['Job', 'Machine', 'What', 'Down', 'Parts', 'Status']" data-jobs>
            @foreach ($jobs as $job)
                <tr wire:key="job-{{ $job->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold">
                        <a href="{{ route('maintenance.job', $job) }}" wire:navigate class="text-link hover:underline">{{ $job->reference() }}</a>
                        <span class="block text-xs font-normal text-ink-faint">{{ $job->kind->label() }} · {{ $job->reported_on->format('d M Y') }}</span>
                    </td>
                    <td data-label="Machine" class="px-4 py-2.5 text-sm text-ink">{{ $job->workCentre?->code }}</td>
                    <td data-label="What" class="px-4 py-2.5 text-sm text-ink-muted">{{ $job->problem ?? '—' }}</td>
                    <td data-label="Down" class="px-4 py-2.5 text-sm text-ink-muted">{{ $downDays[$job->id] > 0 ? $downDays[$job->id].' '.($downDays[$job->id] === 1 ? 'day' : 'days') : '—' }}</td>
                    <td data-label="Parts" class="px-4 py-2.5 text-sm text-ink-muted">{{ (float) $job->parts_cost > 0 ? 'Rs '.number_format($job->parts_cost, 2) : '—' }}</td>
                    <td data-label="Status" class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$job->status->variant()">{{ $job->status->label() }}</x-ui.badge></td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $jobs->links() }}</div>
    @endif
</div>
