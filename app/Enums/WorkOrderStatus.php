<?php

namespace App\Enums;

/**
 * Where a factory's work order stands (App\Actions\WorkOrders): planned (nothing
 * has moved), issued (materials are out of stock and held as work in progress),
 * completed (closed: what it made is in stock) or cancelled (materials back).
 */
enum WorkOrderStatus: string
{
    case Planned = 'planned';
    case Issued = 'issued';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Planned',
            self::Issued => 'In progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Planned || $this === self::Issued;
    }
}
