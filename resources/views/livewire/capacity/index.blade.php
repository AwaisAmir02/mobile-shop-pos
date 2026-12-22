<?php

use App\Actions\CapacityLoad;
use App\Support\BatchExpiry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** The load board: each work centre's planned work against what it can do, two weeks at a time. */
new #[Layout('layouts.app')] #[Title('Capacity')] class extends Component
{
    public const DAYS = 14;

    #[Url]
    public string $from = '';

    public function mount(): void
    {
        $this->from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->from) ? $this->from : BatchExpiry::today();
    }

    public function move(int $weeks): void
    {
        $this->from = CarbonImmutable::parse($this->from)->addWeeks($weeks)->toDateString();
    }

    public function today(): void
    {
        $this->from = BatchExpiry::today();
    }

    public function with(): array
    {
        $board = CapacityLoad::board(Auth::user()->shop, $this->from, self::DAYS);
        $hours = fn (float $minutes) => rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.');

        $columns = array_map(fn (string $date) => ['date' => $date, 'day' => CarbonImmutable::parse($date)->format('D'), 'label' => CarbonImmutable::parse($date)->format('d M')], $board['dates']);
        $range = $columns !== [] ? $columns[0]['label'].' to '.CarbonImmutable::parse(end($board['dates']))->format('d M Y') : '';

        return $board + ['hours' => $hours, 'todayDate' => BatchExpiry::today(), 'columns' => $columns, 'range' => $range];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Planned work against what each machine or line can do. Nothing is moved for you.">Capacity</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="capacity" label="Capacity sections" />

    @if ($centres->isEmpty())
        <x-ui.empty-state title="No work centres yet" description="Add your machines and lines on Work Centres, then give products a routing: the steps they go through and the minutes each takes." />
    @else
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-ink-muted">Hours planned / hours it can work, {{ $range }}. Red is more than it can do.</p>
            <div class="flex gap-2">
                <x-ui.button size="sm" variant="secondary" wire:click="move(-1)">Week before</x-ui.button>
                <x-ui.button size="sm" variant="secondary" wire:click="today">Today</x-ui.button>
                <x-ui.button size="sm" variant="secondary" wire:click="move(1)">Week after</x-ui.button>
            </div>
        </div>

        <div class="overflow-x-auto rounded-2xl border border-line bg-surface" data-load-board>
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-line">
                        <th class="sticky left-0 bg-surface px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-ink-faint">Work centre</th>
                        @foreach ($columns as $column)
                            <th @class(['px-2 py-2 text-center text-xs font-semibold text-ink-faint', 'text-link' => $column['date'] === $todayDate])>{{ $column['day'] }}<span class="block font-normal">{{ $column['label'] }}</span></th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($centres as $centre)
                        <tr class="border-b border-line last:border-0" wire:key="centre-{{ $centre->id }}">
                            <th class="sticky left-0 bg-surface px-3 py-2 text-left font-semibold text-ink">{{ $centre->code }}<span class="block text-xs font-normal text-ink-faint">{{ $centre->name }}</span></th>
                            @foreach ($dates as $date)
                                @php($cell = $days[$centre->id][$date])
                                @php($over = $cell['load'] > $cell['minutes'] + 0.5)
                                <td @class(['min-w-[4.5rem] px-2 py-2 text-center tabular-nums', 'bg-danger-soft text-danger font-semibold' => $over, 'bg-surface-sunken text-ink-faint' => $cell['closed'] !== null && ! $over, 'text-ink' => ! $over && $cell['closed'] === null])
                                    title="{{ $cell['closed'] ?? $cell['people'].' '.($cell['people'] === 1 ? 'person' : 'people') }}" @if ($over) data-overloaded @endif>
                                    @if ($cell['closed'] !== null && $cell['load'] == 0)
                                        <span class="text-xs">Shut</span>
                                    @else
                                        {{ $hours($cell['load']) }}<span class="text-ink-faint">/{{ $hours($cell['minutes']) }}</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($unscheduled !== [])
            <x-ui.card title="Waiting for dates" description="Open work orders with a routing but no planned dates: they aren't on the board yet" class="mt-6" data-unscheduled>
                <ul class="divide-y divide-line text-sm">
                    @foreach ($unscheduled as $row)
                        <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="unscheduled-{{ $row['order']->id }}">
                            <a href="{{ route('work-orders.show', $row['order']) }}" wire:navigate class="text-link hover:underline">{{ $row['order']->reference() }} · {{ $row['order']->product?->name }}</a>
                            <span class="text-ink-muted">{{ $hours($row['minutes']) }} h of work</span>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif
    @endif
</div>
