{{-- A work order's routing: hours per step, and the earliest dates on request. Needs $capacity from orderCapacity(). --}}
<div class="mb-4 rounded-xl border border-line bg-surface px-4 py-3 text-sm" data-order-capacity>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">
            <span class="font-semibold text-ink">Still needs:</span>
            {{ collect($capacity['steps'])->map(fn ($step) => $step['name'].' '.$step['hours'].' h at '.$step['centre'])->implode(', ') }}
            · {{ $capacity['hours'] }} h in all
        </p>
        <x-ui.button size="sm" variant="secondary" wire:click="suggestDates" data-suggest-dates>Earliest dates</x-ui.button>
    </div>
    @if ($capacityNote)
        <p class="mt-2 text-warning" data-capacity-note>{{ $capacityNote }}</p>
    @endif
</div>
