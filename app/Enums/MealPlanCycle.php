<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/** How often a meal plan or standing order is billed (App\Actions\MealPlanBilling). */
enum MealPlanCycle: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function label(): string
    {
        return match ($this) {
            self::Daily => 'Every day',
            self::Weekly => 'Every week',
            self::Monthly => 'Every month',
        };
    }

    /** The period a date falls in: its key ("2026-12-24", "2026-W52", "2026-12") and its first and last day. @return array{0: string, 1: CarbonImmutable, 2: CarbonImmutable} */
    public function periodOf(CarbonImmutable $date): array
    {
        return match ($this) {
            self::Daily => [$date->toDateString(), $date->startOfDay(), $date->startOfDay()],
            self::Weekly => [$date->isoFormat('GGGG-[W]WW'), $date->startOfWeek(CarbonImmutable::MONDAY)->startOfDay(), $date->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay()],
            self::Monthly => [$date->format('Y-m'), $date->startOfMonth()->startOfDay(), $date->endOfMonth()->startOfDay()],
        };
    }

    /** A period's key in words: "24 Dec 2026", "Week of 21 Dec 2026", "Dec 2026". */
    public function periodLabel(CarbonImmutable $start): string
    {
        return match ($this) {
            self::Daily => $start->format('d M Y'),
            self::Weekly => 'Week of '.$start->format('d M Y'),
            self::Monthly => $start->format('M Y'),
        };
    }
}
