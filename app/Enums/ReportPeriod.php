<?php

namespace App\Enums;

use Carbon\CarbonInterface;

/** How a report's subtotals are grouped over time. */
enum ReportPeriod: string
{
    case Day = 'day';
    case Month = 'month';

    public function label(): string
    {
        return match ($this) {
            self::Day => 'Day',
            self::Month => 'Month',
        };
    }

    /** The period a date falls in, as a sortable key: "2026-12-01" or "2026-12". */
    public function keyFor(CarbonInterface $date): string
    {
        return $this === self::Month ? $date->format('Y-m') : $date->toDateString();
    }

    /** "01 Dec 2026" or "Dec 2026". */
    public function labelFor(string $key): string
    {
        return $this === self::Month
            ? \Carbon\Carbon::parse($key.'-01')->format('M Y')
            : \Carbon\Carbon::parse($key)->format('d M Y');
    }
}
