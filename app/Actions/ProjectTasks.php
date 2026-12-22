<?php

namespace App\Actions;

use App\Enums\TaskStatus;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The tasks on an agency's project. A task belongs to one
 * project and, once someone takes it, one staff record. Giving a task to
 * someone puts them on the project's team, so a role that sees only its own
 * projects (ProjectScope) always sees the work it was given. A project that
 * is completed or cancelled keeps its tasks as they were.
 *
 * Which projects the signed-in user may touch is the screen's question
 * (ProjectScope); this only checks that everything belongs together.
 */
class ProjectTasks
{
    /** @param  array{title?: mixed, details?: mixed, employeeId?: mixed, dueOn?: mixed, status?: mixed}  $data */
    public static function save(Project $project, ?ProjectTask $task, array $data, ?int $userId): ProjectTask
    {
        self::needsOpen($project);

        if ($task !== null && $task->project_id !== $project->id) {
            throw ValidationException::withMessages(['projectId' => 'A task stays on the project it was made for.']);
        }

        $title = trim((string) ($data['title'] ?? ''));

        if ($title === '' || mb_strlen($title) > 160) {
            throw ValidationException::withMessages(['title' => $title === '' ? 'Say what needs doing.' : 'Keep it under 160 letters, and put the rest in the details.']);
        }

        $dueOn = filled($data['dueOn'] ?? null) ? (string) $data['dueOn'] : null;

        if ($dueOn !== null && (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dueOn, $d) || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1]))) {
            throw ValidationException::withMessages(['dueOn' => 'Enter the day it is due, or leave it blank.']);
        }

        $employeeId = filled($data['employeeId'] ?? null) ? (int) $data['employeeId'] : null;

        // Someone who has left can keep a task they already had, but isn't given a new one.
        if ($employeeId !== null && $employeeId !== $task?->employee_id
            && ! Employee::withoutGlobalScopes()->where('shop_id', $project->shop_id)->where('is_active', true)->whereKey($employeeId)->exists()) {
            throw ValidationException::withMessages(['employeeId' => 'Choose someone from your staff.']);
        }

        $status = TaskStatus::tryFrom((string) ($data['status'] ?? '')) ?? $task?->status ?? TaskStatus::ToDo;

        return DB::transaction(function () use ($project, $task, $title, $data, $employeeId, $dueOn, $status, $userId) {
            $given = $employeeId !== null && $employeeId !== $task?->employee_id;
            $task ??= new ProjectTask(['shop_id' => $project->shop_id, 'project_id' => $project->id, 'user_id' => $userId]);
            $task->fill([
                'title' => $title,
                'details' => filled($data['details'] ?? null) ? mb_substr(trim((string) $data['details']), 0, 5000) : null,
                'employee_id' => $employeeId,
                'due_on' => $dueOn,
            ]);
            self::setStatus($task, $status);
            $task->save();

            // Only when it is given to them: someone taken off the team since doesn't come back by an edit.
            if ($given) {
                $project->members()->syncWithoutDetaching([$employeeId => ['shop_id' => $project->shop_id]]);
            }

            return $task;
        });
    }

    public static function move(ProjectTask $task, TaskStatus $status): void
    {
        self::needsOpen($task->project);
        self::setStatus($task, $status);
        $task->save();
    }

    /** Hours logged on it stay on the project. */
    public static function remove(ProjectTask $task): void
    {
        self::needsOpen($task->project);
        $task->delete();
    }

    protected static function setStatus(ProjectTask $task, TaskStatus $status): void
    {
        $task->done_at = $status === TaskStatus::Done ? ($task->done_at ?? now()) : null;
        $task->status = $status;
    }

    protected static function needsOpen(Project $project): void
    {
        if (! $project->isActive()) {
            throw ValidationException::withMessages(['task' => 'This project is '.strtolower($project->status->label()).', so its tasks stay as they are.']);
        }
    }
}
