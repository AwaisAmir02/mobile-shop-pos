@if ($task->due_on)
    <span>{{ $task->due_on->format('d M Y') }}</span>
    @if ($task->isLate())
        <x-ui.badge variant="danger" data-late>Late</x-ui.badge>
    @elseif (! $task->isDone() && $task->due_on->toDateString() === $today)
        <x-ui.badge variant="warning">Today</x-ui.badge>
    @endif
@else
    <span class="text-ink-faint">No date</span>
@endif
