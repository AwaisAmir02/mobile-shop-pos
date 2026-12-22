<?php

use App\Actions\MaintenanceJobs;
use App\Livewire\Concerns\Toasts;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePart;
use App\Models\Product;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One maintenance job: the days the machine was down, the spare parts used, and finishing or cancelling it. */
new #[Layout('layouts.app')] #[Title('Maintenance Job')] class extends Component
{
    use Toasts;

    public MaintenanceJob $job;

    public string $problem = '';
    public string $downFrom = '';
    public string $downTo = '';

    public string $partId = '';
    public string $partQuantity = '';
    public string $usedOn = '';

    public string $doneOn = '';
    public string $backOn = '';
    public string $workDone = '';
    public string $cancelReason = '';

    public function mount(MaintenanceJob $job): void
    {
        $this->job = $job;
        $this->problem = (string) $job->problem;
        $this->downFrom = (string) $job->down_from?->toDateString();
        $this->downTo = (string) $job->down_to?->toDateString();
        $this->usedOn = $this->doneOn = BatchExpiry::today();
    }

    public function saveDetails(): void
    {
        $this->resetErrorBag();
        MaintenanceJobs::update($this->job, ['problem' => $this->problem, 'downFrom' => $this->downFrom, 'downTo' => $this->downTo]);
        $this->toastSuccess('Saved.');
    }

    public function usePart(): void
    {
        $this->resetErrorBag();
        $part = MaintenanceJobs::usePart($this->job, (int) $this->partId, $this->partQuantity, $this->usedOn, Auth::id());
        $this->reset('partId', 'partQuantity');
        $this->job->refresh();
        $this->toastSuccess('Taken from stock at Rs '.number_format((float) $part->cost, 2).'.');
    }

    public function undoPart(int $id): void
    {
        MaintenanceJobs::undoPart(MaintenancePart::query()->where('maintenance_job_id', $this->job->id)->findOrFail($id), Auth::id());
        $this->job->refresh();
        $this->toastSuccess('Put back in stock.');
    }

    public function complete(): void
    {
        $this->resetErrorBag();
        MaintenanceJobs::complete($this->job, $this->doneOn, $this->workDone, $this->backOn, Auth::id());
        $this->dispatch('close-modal', name: 'complete-job');
        $this->job->refresh();
        $this->toastSuccess('Done.');
    }

    public function cancel(): void
    {
        MaintenanceJobs::cancel($this->job, $this->cancelReason, Auth::id());
        $this->dispatch('close-modal', name: 'cancel-job');
        $this->job->refresh();
        $this->toastSuccess('Cancelled. Its parts are back in stock.');
    }

    public function with(): array
    {
        $open = $this->job->isOpen();

        return [
            'open' => $open,
            'parts' => $this->job->parts()->with('product')->get(),
            'choices' => $open ? Product::query()->whereNull('archived_at')->where('type', '!=', 'sim')->orderBy('name')->limit(1000)->get(['id', 'name', 'unit', 'stock_quantity']) : collect(),
            'downUntil' => $this->job->downUntil(BatchExpiry::today()),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('maintenance.jobs') }}" back-label="Maintenance Jobs" subtitle="{{ $job->reference() }} · {{ $job->kind->label() }} · {{ $job->status->label() }}">{{ $job->workCentre?->code }} · {{ $job->workCentre?->name }}</x-ui.page-header>
    </x-slot>

    @if ($open)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button x-on:click="$dispatch('open-modal', { name: 'complete-job' })" data-complete-job>Mark as done</x-ui.button>
            <x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'cancel-job' })">Cancel job</x-ui.button>
        </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-5">
        <x-ui.card title="The job" class="lg:col-span-2" data-job-details>
            @if ($open)
                <form wire:submit="saveDetails" class="space-y-3 p-4">
                    <x-ui.field label="What is done or went wrong" name="problem" for="jobProblem"><x-ui.input wire:model="problem" id="jobProblem" maxlength="500" /></x-ui.field>
                    <div class="grid grid-cols-2 gap-3">
                        <x-ui.field label="Down from" name="downFrom" for="jobDownFrom"><x-ui.input wire:model="downFrom" id="jobDownFrom" type="date" /></x-ui.field>
                        <x-ui.field label="Back on" name="downTo" for="jobDownTo" help="Blank while it is down"><x-ui.input wire:model="downTo" id="jobDownTo" type="date" /></x-ui.field>
                    </div>
                    <x-ui.button type="submit" size="sm" variant="secondary">Save</x-ui.button>
                </form>
            @else
                <dl class="space-y-2 p-4 text-sm">
                    <div><dt class="text-ink-faint">What</dt><dd class="text-ink">{{ $job->problem ?? '—' }}</dd></div>
                    <div><dt class="text-ink-faint">Work done</dt><dd class="text-ink">{{ $job->work_done ?? '—' }}</dd></div>
                    <div><dt class="text-ink-faint">Done on</dt><dd class="text-ink">{{ $job->done_on?->format('d M Y') ?? '—' }}</dd></div>
                    @if ($job->cancel_reason)
                        <div><dt class="text-ink-faint">Why cancelled</dt><dd class="text-ink">{{ $job->cancel_reason }}</dd></div>
                    @endif
                </dl>
            @endif
            <p class="border-t border-line px-4 py-3 text-sm text-ink-muted" data-downtime>
                Reported {{ $job->reported_on->format('d M Y') }}{{ $job->plan ? ' from the schedule '.$job->plan->name : '' }}.
                @if ($job->down_from)
                    Down {{ $job->down_from->format('d M') }} to {{ \Illuminate\Support\Carbon::parse($downUntil)->format('d M Y') }}{{ $open && ! $job->down_to ? ', still down' : '' }}.
                @else
                    Not down.
                @endif
            </p>
        </x-ui.card>

        <x-ui.card title="Spare parts" description="Taken from stock at cost, as a Repairs & Maintenance expense" class="lg:col-span-3" data-parts>
            @if ($parts->isNotEmpty())
                <ul class="divide-y divide-line text-sm">
                    @foreach ($parts as $part)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5" wire:key="part-{{ $part->id }}">
                            <span class="text-ink">{{ $part->product?->unit->amount($part->quantity) }} {{ $part->product?->name }} <span class="text-ink-faint">· {{ $part->used_on->format('d M') }}</span></span>
                            <span class="flex items-center gap-3">
                                <span class="font-semibold text-ink">Rs {{ number_format($part->cost, 2) }}</span>
                                @if ($open)
                                    <button type="button" wire:click="undoPart({{ $part->id }})" wire:confirm="Put {{ $part->product?->name }} back in stock?" class="text-xs text-ink-faint hover:text-danger">Put back</button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                    <li class="flex justify-between px-4 py-2.5 font-semibold"><span class="text-ink">In all</span><span class="text-ink">Rs {{ number_format($job->parts_cost, 2) }}</span></li>
                </ul>
            @endif
            @if ($open)
                <form wire:submit="usePart" class="grid gap-3 border-t border-line p-4 sm:grid-cols-6" data-use-part>
                    <div class="sm:col-span-3">
                        <x-ui.field label="Part" name="partId" for="partProduct">
                            <div wire:key="part-product-{{ $parts->count() }}">
                                <x-ui.select wire:model="partId" id="partProduct">
                                    <option value="">Choose…</option>
                                    @foreach ($choices as $choice)
                                        <option value="{{ $choice->id }}">{{ $choice->name }} ({{ $choice->stockLabel() }})</option>
                                    @endforeach
                                </x-ui.select>
                            </div>
                        </x-ui.field>
                    </div>
                    <div class="sm:col-span-1"><x-ui.field label="How many" name="partQuantity" for="partQty"><x-ui.input wire:model="partQuantity" id="partQty" type="number" min="0" step="any" /></x-ui.field></div>
                    <div class="sm:col-span-2"><x-ui.field label="Used on" name="usedOn" for="partDate"><x-ui.input wire:model="usedOn" id="partDate" type="date" /></x-ui.field></div>
                    <div class="sm:col-span-6"><x-ui.button type="submit" size="sm">Take from stock</x-ui.button></div>
                </form>
            @elseif ($parts->isEmpty())
                <p class="p-4 text-sm text-ink-muted">No parts used.</p>
            @endif
        </x-ui.card>
    </div>

    @if ($open)
        <x-ui.modal name="complete-job" max-width="md">
            <form wire:submit="complete" class="space-y-4 p-6" data-complete-form>
                <h2 class="text-lg font-bold text-ink">Mark {{ $job->reference() }} as done</h2>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Done on" name="doneOn" for="doneOn"><x-ui.input wire:model="doneOn" id="doneOn" type="date" /></x-ui.field>
                    @if ($job->down_from)
                        <x-ui.field label="Back on" name="downTo" for="backOn" help="Blank: the day it was done"><x-ui.input wire:model="backOn" id="backOn" type="date" /></x-ui.field>
                    @endif
                </div>
                <x-ui.field label="Work done" name="workDone" for="workDone" help="Optional"><x-ui.input wire:model="workDone" id="workDone" maxlength="1000" /></x-ui.field>
                @if ($job->plan)
                    <p class="text-sm text-ink-muted">The schedule {{ $job->plan->name }} counts again from this day.</p>
                @endif
                <div class="flex justify-end gap-3">
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'complete-job' })">Cancel</x-ui.button>
                    <x-ui.button type="submit">Done</x-ui.button>
                </div>
            </form>
        </x-ui.modal>

        <x-ui.modal name="cancel-job" max-width="md">
            <form wire:submit="cancel" class="space-y-4 p-6">
                <h2 class="text-lg font-bold text-ink">Cancel {{ $job->reference() }}?</h2>
                <p class="text-sm text-ink-muted">Every part goes back to stock and its expense is cancelled. The machine no longer counts as down for it.</p>
                <x-ui.field label="Why" name="cancelReason" for="cancelReason" help="Optional"><x-ui.input wire:model="cancelReason" id="cancelReason" maxlength="255" /></x-ui.field>
                <div class="flex justify-end gap-3">
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-job' })">Keep it</x-ui.button>
                    <x-ui.button type="submit" variant="danger">Cancel job</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif
</div>
