{{-- A month of work orders, each on every day it is planned for (or the day it is due). Weeks on a wide screen, a list of days on a phone. --}}
<div class="mb-4 flex items-center justify-center gap-3 text-sm">
    <button type="button" wire:click="$set('month', '{{ $calendar['previous'] }}')" class="rounded-full border border-line px-3 py-1 text-ink-muted" aria-label="Previous month">‹</button>
    <span class="w-32 text-center font-semibold text-ink" data-month>{{ $calendar['label'] }}</span>
    <button type="button" wire:click="$set('month', '{{ $calendar['next'] }}')" class="rounded-full border border-line px-3 py-1 text-ink-muted" aria-label="Next month">›</button>
</div>

<div class="hidden overflow-hidden rounded-2xl border border-line bg-surface md:block" data-calendar>
    <div class="grid grid-cols-7 border-b border-line text-xs font-semibold uppercase tracking-wide text-ink-faint">
        @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $name)<span class="px-2 py-2">{{ $name }}</span>@endforeach
    </div>
    <div class="grid grid-cols-7">
        @foreach ($calendar['days'] as $date => $day)
            <div wire:key="cal-{{ $date }}" @class(['min-h-24 min-w-0 border-b border-r border-line p-1.5', 'bg-surface-sunken' => ! $day['inMonth']])>
                <span @class(['mb-1 inline-block px-1 text-xs', 'rounded-full bg-primary font-bold text-on-primary' => $date === $today, 'text-ink-faint' => $date !== $today])>{{ (int) substr($date, 8) }}</span>
                @foreach ($day['orders']->take(4) as $order)
                    @include('livewire.work-orders.partials.calendar-order')
                @endforeach
                @if ($day['orders']->count() > 4)<span class="block px-1 text-xs text-ink-faint">{{ $day['orders']->count() - 4 }} more</span>@endif
            </div>
        @endforeach
    </div>
</div>

<div class="space-y-3 md:hidden" data-calendar-days>
    @forelse (array_filter($calendar['days'], fn (array $day) => $day['inMonth'] && $day['orders']->isNotEmpty()) as $date => $day)
        <section wire:key="day-{{ $date }}">
            <h2 class="mb-1 text-sm font-semibold text-ink-muted">{{ \Carbon\Carbon::parse($date)->format('D d M') }}</h2>
            @foreach ($day['orders'] as $order)
                @include('livewire.work-orders.partials.calendar-order')
            @endforeach
        </section>
    @empty
        <p class="text-center text-sm text-ink-faint">Nothing is planned this month.</p>
    @endforelse
</div>

@if ($calendar['undated']->isNotEmpty())
    <div class="mt-4 rounded-2xl border border-line bg-surface p-4 text-sm" data-undated>
        <p class="mb-2 font-semibold text-ink">No dates yet</p>
        <div class="grid gap-1 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($calendar['undated'] as $order)
                @include('livewire.work-orders.partials.calendar-order')
            @endforeach
        </div>
    </div>
@endif
