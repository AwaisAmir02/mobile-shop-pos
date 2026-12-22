{{-- A task's menu, on the list and on a board card. --}}
<x-ui.row-actions label="Actions for {{ $task->title }}">
    <x-ui.menu-item wire:click="open({{ $task->id }})">Open</x-ui.menu-item>
    @if ($task->project->isActive())
        @foreach (\App\Enums\TaskStatus::cases() as $to)
            @if ($to !== $task->status)
                <x-ui.menu-item wire:click="move({{ $task->id }}, '{{ $to->value }}')">{{ $to === \App\Enums\TaskStatus::Done ? 'Mark done' : 'Move to '.$to->label() }}</x-ui.menu-item>
            @endif
        @endforeach
        @if ($logsHours)
            <x-ui.menu-item href="{{ route('timesheets.index', ['project' => $task->project_id, 'task' => $task->id]) }}">Log hours</x-ui.menu-item>
        @endif
        @if ($mayRemoveAny || $task->user_id === auth()->id())
            <x-ui.menu-divider />
            <x-ui.menu-item danger wire:click="remove({{ $task->id }})" confirm="Remove {{ $task->title }}? Hours logged on it stay on the project." confirm-label="Remove">Remove</x-ui.menu-item>
        @endif
    @endif
</x-ui.row-actions>
