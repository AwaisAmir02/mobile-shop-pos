<?php

use App\Enums\JobCardStatus;
use App\Enums\JobLineKind;
use App\Models\JobCardItem;
use App\Support\UnitHistory;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Unit history (repair workshops): every job done on one unit, found by its
 * serial, chassis or registration number, with what was wrong, what was
 * found, the parts fitted and the warranty, newest first.
 */
new #[Layout('layouts.app')] #[Title('Unit History')] class extends Component
{
    #[Url(as: 'serial', except: '')]
    public string $serial = '';

    public function with(): array
    {
        $ref = JobCardItem::normalizeRef($this->serial);
        $jobs = $ref !== null ? UnitHistory::for(Auth::user()->shop_id, $ref) : collect();
        $today = now('Asia/Karachi')->toDateString();

        return [
            'ref' => $ref,
            'jobs' => $jobs,
            'today' => $today,
            'underWarranty' => $jobs->first(fn ($job) => $job->status !== JobCardStatus::Cancelled && $job->underWarrantyOn($today)),
            'spent' => round($jobs->reject(fn ($job) => $job->status === JobCardStatus::Cancelled)->sum(fn ($job) => $job->total()), 2),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('job-cards.index') }}" back-label="Job Cards"
            subtitle="Every job done on one unit, by its serial, chassis or registration number">Unit History</x-ui.page-header>
    </x-slot>

    <div class="mb-5 max-w-xl">
        <x-ui.field label="Serial, chassis or registration no." name="serial" for="unitSerial" help="Spaces, dashes and capitals don't matter.">
            <x-ui.input wire:model.live.debounce.400ms="serial" id="unitSerial" type="search" autocomplete="off" placeholder="e.g. 4521K88710" autofocus data-unit-search />
        </x-ui.field>
    </div>

    @if ($ref === null)
        <x-ui.empty-state title="Type a unit's number" description="Look up a unit when it comes back, to see what was done before and whether it is still under warranty." />
    @elseif ($jobs->isEmpty())
        <x-ui.empty-state title="No jobs for {{ $ref }}" description="This unit hasn't been in before, or its number was saved differently on its job card." data-unit-empty />
    @else
        <div class="mb-4 flex flex-wrap items-center gap-2 text-sm" data-unit-summary>
            <x-ui.badge>{{ $jobs->count() }} {{ $jobs->count() === 1 ? 'job' : 'jobs' }}</x-ui.badge>
            <span class="text-ink-muted">First in {{ $jobs->last()->received_on->format('d M Y') }} · Rs {{ number_format($spent, 0) }} billed in all</span>
            @if ($underWarranty)
                <x-ui.badge variant="success" data-unit-warranty>Under warranty until {{ $underWarranty->warranty_until->format('d M Y') }} ({{ $underWarranty->number() }})</x-ui.badge>
            @endif
        </div>

        <ol class="space-y-3" data-unit-history>
            @foreach ($jobs as $job)
                @php
                    $item = $job->matchedItem;
                    $parts = $job->lines->filter(fn ($line) => $line->kind === JobLineKind::Part && ($line->job_card_item_id === null || $line->job_card_item_id === $item->id));
                @endphp
                <li wire:key="unit-job-{{ $job->id }}">
                    <x-ui.card>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <a href="{{ route('job-cards.show', $job) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $job->number() }}</a>
                                <span class="text-sm text-ink-faint">· {{ $job->received_on->format('d M Y') }}{{ $job->delivered_at
                                    ? ' to '.$job->delivered_at->timezone('Asia/Karachi')->format('d M Y') : '' }}</span>
                                <p class="text-sm text-ink">{{ $item->label }}
                                    <span class="text-ink-faint">· {{ $job->customer?->name }}{{ $job->technician ? ' · '.$job->technician->name : '' }}</span></p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <x-ui.badge :variant="match ($job->status) {
                                    JobCardStatus::Delivered => 'neutral', JobCardStatus::Cancelled => 'danger', JobCardStatus::Ready => 'success', default => 'brand',
                                }">{{ $job->status->label() }}</x-ui.badge>
                                @if ($job->status !== JobCardStatus::Cancelled && $job->underWarrantyOn($today))
                                    <x-ui.badge variant="success">Warranty to {{ $job->warranty_until->format('d M') }}</x-ui.badge>
                                @endif
                                <span class="text-sm font-semibold tabular-nums text-ink">Rs {{ number_format($job->total(), 0) }}</span>
                            </div>
                        </div>
                        <dl class="mt-2 space-y-1 text-sm">
                            @if ($item->problem)<div><dt class="inline text-ink-faint">Problem:</dt> <dd class="inline text-ink">{{ $item->problem }}</dd></div>@endif
                            @if ($item->findings)<div><dt class="inline text-ink-faint">Found:</dt> <dd class="inline text-ink">{{ $item->findings }}</dd></div>@endif
                            @if ($parts->isNotEmpty())
                                <div><dt class="inline text-ink-faint">Parts:</dt> <dd class="inline text-ink">{{ $parts
                                    ->map(fn ($line) => $line->description.((float) $line->quantity !== 1.0 ? ' × '.(float) $line->quantity : ''))->implode(', ') }}</dd></div>
                            @endif
                            @if ($job->status === JobCardStatus::Cancelled && $job->cancel_reason)
                                <div><dt class="inline text-ink-faint">Cancelled:</dt> <dd class="inline text-ink">{{ $job->cancel_reason }}</dd></div>
                            @endif
                        </dl>
                    </x-ui.card>
                </li>
            @endforeach
        </ol>
    @endif
</div>
