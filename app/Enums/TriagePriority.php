<?php

namespace App\Enums;

/**
 * How urgently an emergency arrival must be seen: the five colour levels
 * most emergency rooms triage by (red first), each with the longest wait
 * it should have before a doctor sees the patient.
 */
enum TriagePriority: string
{
    case Red = 'red';
    case Orange = 'orange';
    case Yellow = 'yellow';
    case Green = 'green';
    case Blue = 'blue';

    public function label(): string
    {
        return match ($this) {
            self::Red => 'Red · Immediate',
            self::Orange => 'Orange · Very urgent',
            self::Yellow => 'Yellow · Urgent',
            self::Green => 'Green · Standard',
            self::Blue => 'Blue · Non-urgent',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Red => 'danger',
            self::Orange, self::Yellow => 'warning',
            self::Green => 'success',
            self::Blue => 'info',
        };
    }

    /** The longest wait before a doctor sees them, in minutes. */
    public function targetMinutes(): int
    {
        return match ($this) {
            self::Red => 0,
            self::Orange => 10,
            self::Yellow => 60,
            self::Green => 120,
            self::Blue => 240,
        };
    }

    /** Most urgent first, for sorting. */
    public function rank(): int
    {
        return array_search($this, self::cases(), true);
    }
}
