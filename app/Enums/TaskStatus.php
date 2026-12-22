<?php

namespace App\Enums;

/** Where a task on a project stands (App\Actions\ProjectTasks): the columns of the board, in order. */
enum TaskStatus: string
{
    case ToDo = 'todo';
    case InProgress = 'in_progress';
    case Done = 'done';

    public function label(): string
    {
        return match ($this) {
            self::ToDo => 'To do',
            self::InProgress => 'In progress',
            self::Done => 'Done',
        };
    }

    /** The badge it shows as (x-ui.badge). */
    public function variant(): string
    {
        return match ($this) {
            self::ToDo => 'neutral',
            self::InProgress => 'info',
            self::Done => 'success',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(fn (self $status) => $status->label(), self::cases()));
    }
}
