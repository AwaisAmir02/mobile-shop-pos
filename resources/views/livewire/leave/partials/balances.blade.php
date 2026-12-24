{{-- Staff leave: days left this year, per staff member and leave type. --}}
@php($active = $types->where('is_active', true))
@if ($staff->isEmpty() || $active->isEmpty())
    <x-ui.empty-state title="Nothing to show yet" description="Add staff and leave types to see what each person has left." />
@else
    <p class="mb-2 text-sm text-ink-muted">Days left in {{ $year }}. Tap a number to give someone a different allowance this year.</p>
    <x-ui.table :headers="['Staff', ...$active->pluck('name')->all()]" stack data-leave-balances>
        @foreach ($staff as $e)
            <x-ui.table-row wire:key="lb-{{ $e->id }}">
                <x-ui.table-cell label="Staff" primary><span class="font-semibold">{{ $e->name }}</span></x-ui.table-cell>
                @foreach ($active as $t)
                    <x-ui.table-cell :label="$t->name">
                        <button type="button" class="tabular-nums text-link hover:underline" wire:click="openAllowance({{ $e->id }}, {{ $t->id }})"
                            data-balance="{{ $e->id }}-{{ $t->id }}">{{ ($balances[$e->id][$t->id] ?? null) === null ? 'No limit' : App\Actions\Leaves::days($balances[$e->id][$t->id]) }}</button>
                    </x-ui.table-cell>
                @endforeach
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
