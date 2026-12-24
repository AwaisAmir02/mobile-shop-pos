<?php

namespace App\Support;

use App\Models\Shop;
use Illuminate\Validation\ValidationException;

/**
 * A college's grade point table for semester courses, kept on the shop
 * (shops.gpa_bands) and apart from the percentage grading scales annual
 * classes use, so FA/FSc grading never changes. Marks are out of 100; each
 * band is the lowest percentage for a letter and its points on a 4.0 scale.
 * The band with 0 points is the fail grade: its credit hours are attempted
 * but not earned.
 */
class GradePoints
{
    /** A common HEC-style table; every college can change it. */
    public const STARTER = [
        ['min' => 85, 'grade' => 'A', 'points' => 4.0],
        ['min' => 80, 'grade' => 'A-', 'points' => 3.7],
        ['min' => 75, 'grade' => 'B+', 'points' => 3.3],
        ['min' => 71, 'grade' => 'B', 'points' => 3.0],
        ['min' => 68, 'grade' => 'B-', 'points' => 2.7],
        ['min' => 64, 'grade' => 'C+', 'points' => 2.3],
        ['min' => 61, 'grade' => 'C', 'points' => 2.0],
        ['min' => 58, 'grade' => 'C-', 'points' => 1.7],
        ['min' => 54, 'grade' => 'D+', 'points' => 1.3],
        ['min' => 50, 'grade' => 'D', 'points' => 1.0],
        ['min' => 0, 'grade' => 'F', 'points' => 0.0],
    ];

    public const MAX_POINTS = 4.0;

    /** @return list<array{min: float, grade: string, points: float}> highest first */
    public static function bandsFor(Shop $shop): array
    {
        $bands = is_array($shop->gpa_bands) && $shop->gpa_bands !== [] ? $shop->gpa_bands : self::STARTER;

        return collect($bands)
            ->map(fn ($b) => ['min' => (float) ($b['min'] ?? 0), 'grade' => (string) ($b['grade'] ?? ''), 'points' => (float) ($b['points'] ?? 0)])
            ->sortByDesc('min')
            ->values()
            ->all();
    }

    /**
     * The grade and points for marks out of 100. Below every band is the lowest band.
     *
     * @param  list<array{min: float, grade: string, points: float}>  $bands
     * @return array{grade: string, points: float}
     */
    public static function gradeFor(float $marks, array $bands): array
    {
        foreach ($bands as $band) {
            if (round($marks, 2) >= $band['min']) {
                return ['grade' => $band['grade'], 'points' => $band['points']];
            }
        }

        $last = $bands[count($bands) - 1] ?? ['grade' => 'F', 'points' => 0.0];

        return ['grade' => $last['grade'], 'points' => $last['points']];
    }

    /**
     * Saves the college's table. It applies to marks entered from now on and
     * to every open semester's grades when it is published; a published
     * semester keeps the grades it was published with.
     *
     * @param  list<array{min?: mixed, grade?: mixed, points?: mixed}>  $bands
     */
    public static function save(Shop $shop, array $bands): void
    {
        $clean = [];

        foreach ($bands as $i => $band) {
            $grade = trim((string) ($band['grade'] ?? ''));
            $min = $band['min'] ?? '';
            $points = $band['points'] ?? '';

            if ($grade === '' && ($min === '' || $min === null) && ($points === '' || $points === null)) {
                continue;
            }

            if ($grade === '' || ! is_numeric($min) || (float) $min < 0 || (float) $min > 100) {
                throw ValidationException::withMessages(['gpaBands.'.$i => 'Each grade needs a letter and a lowest mark from 0 to 100.']);
            }

            if (! is_numeric($points) || (float) $points < 0 || (float) $points > self::MAX_POINTS) {
                throw ValidationException::withMessages(['gpaBands.'.$i => 'Grade points go from 0 to 4.']);
            }

            $clean[] = ['min' => round((float) $min, 2), 'grade' => mb_substr($grade, 0, 4), 'points' => round((float) $points, 2)];
        }

        if ($clean === []) {
            throw ValidationException::withMessages(['gpaBands' => 'Add at least one grade.']);
        }

        if (count(array_unique(array_column($clean, 'min'))) !== count($clean)) {
            throw ValidationException::withMessages(['gpaBands' => 'Two grades start at the same mark.']);
        }

        if (! in_array(0.0, array_column($clean, 'min'), true)) {
            throw ValidationException::withMessages(['gpaBands' => 'One grade must start at 0, for the lowest marks.']);
        }

        usort($clean, fn ($a, $b) => $b['min'] <=> $a['min']);
        $shop->forceFill(['gpa_bands' => $clean])->save();
    }

    /** "3.47", the way GPAs are always printed. */
    public static function format(?float $gpa): string
    {
        return $gpa === null ? '—' : number_format($gpa, 2);
    }
}
