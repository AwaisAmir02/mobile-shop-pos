<?php

namespace App\Enums;

/** Where a lab or radiology test is. */
enum LabOrderStatus: string
{
    case Ordered = 'ordered';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Ordered => 'Ordered',
            self::InProgress => 'In progress',
            self::Done => 'Done',
            self::Cancelled => 'Cancelled',
        };
    }

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Ordered, self::InProgress];
    }
}
