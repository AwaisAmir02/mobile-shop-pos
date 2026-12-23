<?php

namespace App\Actions;

use App\Models\DiningTable;
use Illuminate\Support\Collection;

/**
 * The restaurant floor plan: where each table sits, as a share (0-100) of
 * the plan's width and height, measured to the table's centre. The editor
 * (food-setup.floor) moves tables; Food Orders draws the same plan with each
 * table's live status. Position only: name, area and seats stay on Food Setup.
 */
class FloorPlan
{
    /** Positions snap to this step, so tables line up when dragged by hand. */
    public const STEP = 2.5;

    /** Keeps a table's tile inside the plan's edge. */
    public const MIN = 5.0;

    public const MAX = 95.0;

    /** The tab name for tables with no area. */
    public const NO_AREA = 'Main';

    public static function place(DiningTable $table, float $x, float $y): DiningTable
    {
        $table->update(['floor_x' => self::snap($x), 'floor_y' => self::snap($y)]);

        return $table;
    }

    /** Puts an unplaced table on the first free spot of its area's plan. */
    public static function placeAtFreeSpot(DiningTable $table): DiningTable
    {
        $taken = DiningTable::query()->where('is_active', true)->where('id', '!=', $table->id)
            ->whereNotNull('floor_x')->get(['area', 'floor_x', 'floor_y'])
            ->filter(fn (DiningTable $other) => self::areaOf($other) === self::areaOf($table));

        for ($y = 15.0; $y <= 85.0; $y += 17.5) {
            for ($x = 10.0; $x <= 90.0; $x += 13.0) {
                $clear = $taken->every(fn (DiningTable $other) => abs($other->floor_x - $x) >= 10 || abs($other->floor_y - $y) >= 12);

                if ($clear) {
                    return self::place($table, $x, $y);
                }
            }
        }

        return self::place($table, 50, 50);
    }

    public static function unplace(DiningTable $table): DiningTable
    {
        $table->update(['floor_x' => null, 'floor_y' => null]);

        return $table;
    }

    public static function snap(float $value): float
    {
        $value = round($value / self::STEP) * self::STEP;

        return max(self::MIN, min(self::MAX, $value));
    }

    public static function areaOf(DiningTable $table): string
    {
        return filled($table->area) ? $table->area : self::NO_AREA;
    }

    /**
     * Tables grouped by area, in the order Food Setup lists them.
     *
     * @param  Collection<int, DiningTable>  $tables
     * @return Collection<string, Collection<int, DiningTable>>
     */
    public static function byArea(Collection $tables): Collection
    {
        return $tables->groupBy(fn (DiningTable $table) => self::areaOf($table));
    }

    /** @param  Collection<int, DiningTable>  $tables */
    public static function anyPlaced(Collection $tables): bool
    {
        return $tables->contains(fn (DiningTable $table) => $table->isPlaced());
    }
}
