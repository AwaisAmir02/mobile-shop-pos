<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Geometry for a member's weight line: one point per reading, placed by date so
 * uneven gaps between visits show as gaps. The scale is fitted to the readings
 * (not from zero) so a few kilos of change are visible.
 */
class ProgressChart
{
    public const WIDTH = 480;

    public const HEIGHT = 180;

    public const PADDING = ['top' => 16, 'right' => 16, 'bottom' => 26, 'left' => 36];

    /**
     * @param  array<int, array{date: Carbon, value: float}>  $readings  oldest first, two or more
     * @return array<string, mixed>
     */
    public static function build(array $readings, string $unit): array
    {
        $p = self::PADDING;
        $plotW = self::WIDTH - $p['left'] - $p['right'];
        $plotH = self::HEIGHT - $p['top'] - $p['bottom'];
        $baseline = $p['top'] + $plotH;

        $values = array_column($readings, 'value');
        [$low, $high] = self::range(min($values), max($values));
        $first = $readings[0]['date']->copy()->startOfDay();
        $days = max(1, $first->diffInDays(end($readings)['date']->copy()->startOfDay()));

        $points = array_map(function (array $r) use ($first, $days, $plotW, $plotH, $p, $low, $high, $unit) {
            $x = $p['left'] + $plotW * $first->diffInDays($r['date']->copy()->startOfDay()) / $days;
            $y = $p['top'] + $plotH - $plotH * ($r['value'] - $low) / ($high - $low);

            return [
                'x' => round($x, 1), 'y' => round($y, 1), 'value' => $r['value'],
                'label' => $r['date']->format('d M Y'), 'text' => rtrim(rtrim(number_format($r['value'], 1), '0'), '.').' '.$unit,
            ];
        }, $readings);

        $step = self::step($high - $low);
        $gridlines = array_map(fn (float $v) => [
            'y' => round($p['top'] + $plotH - $plotH * ($v - $low) / ($high - $low), 1),
            'label' => rtrim(rtrim(number_format($v, 1), '0'), '.'),
        ], range($low, $high, $step));

        $hits = [];
        foreach ($points as $i => $point) {
            $left = $i === 0 ? $p['left'] : ($points[$i - 1]['x'] + $point['x']) / 2;
            $right = $i === count($points) - 1 ? self::WIDTH - $p['right'] : ($point['x'] + $points[$i + 1]['x']) / 2;
            $hits[] = ['x' => round($left, 1), 'width' => round(max(1, $right - $left), 1)];
        }

        return [
            'width' => self::WIDTH, 'height' => self::HEIGHT, 'padding' => $p, 'baseline' => $baseline,
            'points' => $points, 'hits' => $hits, 'gridlines' => $gridlines,
            'line' => collect($points)->map(fn ($pt, $i) => ($i === 0 ? 'M' : 'L').$pt['x'].' '.$pt['y'])->implode(' '),
            'unit' => $unit,
        ];
    }

    /** A scale around the readings on round steps, at least 4 units tall so tiny changes don't look huge. */
    private static function range(float $min, float $max): array
    {
        $pad = max(1, ($max - $min) * 0.15);
        $step = self::step(max(4, $max - $min + 2 * $pad));
        $low = max(0, floor(($min - $pad) / $step) * $step);

        return [$low, max($low + $step * 2, ceil(($max + $pad) / $step) * $step)];
    }

    /** 1, 2, 5 or 10 times a power of ten, giving three to five gridlines over the span. */
    private static function step(float $span): float
    {
        $raw = $span / 4;
        $magnitude = 10 ** floor(log10($raw));
        foreach ([1, 2, 5, 10] as $nice) {
            if ($raw <= $nice * $magnitude) {
                return $nice * $magnitude;
            }
        }

        return 10 * $magnitude;
    }
}
