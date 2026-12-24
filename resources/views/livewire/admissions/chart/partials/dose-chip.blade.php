{{-- One due time on the MAR (admissions.chart.medicines): open to record it, or recorded with who gave it. --}}
@php
    $dose = $slot['dose'];
    $state = $slot['state'];
    $tone = match ($state) {
        'given' => 'border-line bg-success-soft text-ink',
        'held' => 'border-line bg-surface-sunken text-ink',
        'refused', 'missed' => 'border-line bg-warning-soft text-ink',
        'overdue' => 'border-danger bg-danger-soft text-ink',
        'due' => 'border-primary bg-primary-soft text-ink',
        default => 'border-line text-ink-faint',
    };
    $label = $dose ? $dose->status->label() : match ($state) { 'overdue' => 'Overdue', 'due' => 'Due', default => 'Later' };
@endphp
<div class="flex flex-col items-start" wire:key="slot-{{ $order->id }}-{{ $slot['due']->getTimestamp() }}">
    @if ($dose)
        <button type="button" wire:click="openEntry({{ $dose->id }})" class="rounded-lg border px-2 py-1 text-left text-xs {{ $tone }}" data-dose-state="{{ $state }}"
            title="{{ $dose->user?->name }} at {{ $dose->recorded_at->timezone('Asia/Karachi')->format('g:i A') }}">
            <span class="font-semibold">{{ $slot['due']->timezone('Asia/Karachi')->format('g:i A') }}</span> · {{ $label }}
            <span class="block text-ink-faint">{{ $dose->user?->name }}, {{ $dose->recorded_at->timezone('Asia/Karachi')->format('g:i A') }}</span>
        </button>
    @elseif ($open && ! $slot['due']->isAfter(now()->addHours(App\Actions\MedicationRecord::EARLY_HOURS)))
        <button type="button" wire:click="openDose({{ $order->id }}, '{{ $slot['due']->toIso8601String() }}')" class="rounded-lg border px-2 py-1 text-xs {{ $tone }}" data-dose-state="{{ $state }}">
            <span class="font-semibold">{{ $slot['due']->timezone('Asia/Karachi')->format('g:i A') }}</span> · {{ $label }}
        </button>
    @else
        <span class="rounded-lg border px-2 py-1 text-xs {{ $tone }}" data-dose-state="{{ $state }}">
            <span class="font-semibold">{{ $slot['due']->timezone('Asia/Karachi')->format('g:i A') }}</span> · {{ $dose ? $label : ($state === 'overdue' ? 'Not recorded' : $label) }}
        </span>
    @endif
    @if ($slot['struck']->isNotEmpty())
        <span class="mt-0.5 text-xs text-ink-faint line-through">{{ $slot['struck']->count() }} struck out</span>
    @endif
</div>
