<?php

namespace App\Enums;

/** How urgent a work order is (App\Actions\WorkOrderSchedule): the first thing the schedule is sorted by. */
enum WorkOrderPriority: string
{
    case Urgent = 'urgent';
    case High = 'high';
    case Normal = 'normal';
    case Low = 'low';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Lower comes first. */
    public function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
