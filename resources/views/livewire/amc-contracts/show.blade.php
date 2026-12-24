<?php

use App\Actions\AmcContracts;
use App\Enums\AmcStanding;
use App\Enums\RecordStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\AmcContract;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One maintenance contract: where it stands, what it covers, visits used,
 * its bill, and the jobs raised under it. Bill it, raise a job, renew it.
 */
new #[Layout('layouts.app')] #[Title('Maintenance Contract')] class extends Component
{
    use Toasts;

    public AmcContract $contract;

    public function cancel(): void
    {
        try {
            AmcContracts::cancel($this->contract);
        } catch (ValidationException $e) {
            $this->toastError($e->getMessage());

            return;
        }
        $this->toastSuccess($this->contract->number().' cancelled.');
    }

    public function with(): array
    {
        $contract = $this->contract->fresh(['customer', 'sale']);

        return [
            'c' => $contract,
            'standing' => $contract->standing(),
            'jobs' => $contract->jobCards()->with('items')->get(),
            'live' => $contract->status === RecordStatus::Active,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('amc-contracts.index') }}" back-label="Maintenance Contracts" :subtitle="$c->customer?->name.' · '.$c->unitLine()">{{ $c->number() }}</x-ui.page-header>
    </x-slot>

    <div class="mb-5 flex flex-wrap items-center gap-2" data-amc-standing="{{ $standing->value }}">
        <x-ui.badge :variant="$standing->variant()">{{ $standing->label() }}</x-ui.badge>
        @if ($standing === AmcStanding::NotBilled)
            <x-ui.button size="sm" variant="accent" href="{{ route('sales.index', ['amc' => $c->id]) }}" data-bill-amc>Bill it</x-ui.button>
        @elseif ($c->sale_id)
            <x-ui.button size="sm" variant="secondary" href="{{ route('sales.show', $c->sale_id) }}">{{ $c->sale?->invoiceNumber() }}</x-ui.button>
        @endif
        @if ($live)
            <x-ui.button size="sm" variant="secondary" href="{{ route('job-cards.create', ['amc' => $c->id]) }}" data-raise-job>Raise a job</x-ui.button>
            <x-ui.button size="sm" variant="secondary" href="{{ route('amc-contracts.create', ['contract' => $c->id]) }}">Edit</x-ui.button>
            @if ($c->sale_id)
                <x-ui.button size="sm" variant="secondary" href="{{ route('amc-contracts.create', ['renew' => $c->id]) }}" data-renew-amc>Renew</x-ui.button>
            @endif
        @endif
        @if ($standing === AmcStanding::NotBilled)
            <x-ui.button size="sm" variant="danger-ghost" wire:click="cancel" wire:confirm="Cancel this contract?">Cancel contract</x-ui.button>
        @endif
    </div>

    @if ($standing === AmcStanding::NotBilled)
        <x-ui.alert class="mb-5">Jobs under it are charged in full until it is billed. Bill it to start the cover; it can be paid now or left on credit.</x-ui.alert>
    @endif

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Jobs under it" :description="$c->visitsUsed().' billed'.($c->visits_included ? ' of '.$c->visits_included.' visits' : '')" data-amc-jobs>
                @if ($jobs->isEmpty())
                    <p class="text-sm text-ink-muted">No jobs yet. Use Raise a job when the unit comes in or you visit.</p>
                @else
                    <ul class="divide-y divide-line text-sm">
                        @foreach ($jobs as $job)
                            <li wire:key="amc-job-{{ $job->id }}" class="flex items-center justify-between gap-3 py-2.5">
                                <span class="min-w-0"><a href="{{ route('job-cards.show', $job) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $job->number() }}</a>
                                    <span class="block text-xs text-ink-faint">{{ $job->received_on->format('d M Y') }} · {{
                                        $job->items->pluck('problem')->filter()->implode('; ') ?: $job->unitsLabel() }}</span></span>
                                <x-ui.badge variant="neutral">{{ $job->status->label() }}</x-ui.badge>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </div>

        <x-ui.card title="Contract">
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Customer</dt>
                    <dd class="text-right text-ink"><a href="{{ route('customers.show', $c->customer_id) }}" class="hover:underline" wire:navigate>{{ $c->customer?->name }}</a>
                        <span class="block text-xs text-ink-faint">{{ $c->customer?->phone }}</span></dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Unit</dt>
                    <dd class="text-right text-ink">{{ $c->unit_label }}<span class="block text-xs text-ink-faint">{{ $c->unitDetailsLine() }}</span></dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Period</dt><dd class="text-right text-ink">{{ $c->starts_on->format('d M Y') }} to {{ $c->ends_on->format('d M Y') }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Visits</dt>
                    <dd class="text-ink" data-amc-visits>{{ $c->visits_included ? $c->visitsLeft().' left of '.$c->visits_included : 'As needed' }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Covers</dt><dd class="text-right text-ink">{{ collect($c->coverList())->map->label()->implode(', ') }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt class="text-ink-faint">Price</dt><dd class="text-ink tabular-nums">Rs {{ number_format((float) $c->price, 2) }}</dd>
                </div>
                @if ($c->notes)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Note</dt><dd class="text-right text-ink">{{ $c->notes }}</dd></div>
                @endif
            </dl>
        </x-ui.card>
    </div>
</div>
