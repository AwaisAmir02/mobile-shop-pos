<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Grades by percentage: the school's default, or one a class uses instead
 * (primary against Matric). Bands are kept highest first; a percentage
 * below every band gets the lowest band's grade.
 */
class GradingScale extends Model
{
    use BelongsToShop;

    /** The usual board scale, given to every new school. */
    public const STARTER = [
        ['min' => 80, 'grade' => 'A+', 'remark' => 'Exceptional'],
        ['min' => 70, 'grade' => 'A', 'remark' => 'Excellent'],
        ['min' => 60, 'grade' => 'B', 'remark' => 'Very good'],
        ['min' => 50, 'grade' => 'C', 'remark' => 'Good'],
        ['min' => 40, 'grade' => 'D', 'remark' => 'Fair'],
        ['min' => 33, 'grade' => 'E', 'remark' => 'Satisfactory'],
        ['min' => 0, 'grade' => 'F', 'remark' => 'Needs improvement'],
    ];

    protected $fillable = ['shop_id', 'name', 'bands', 'is_default'];

    protected $attributes = ['is_default' => false];

    protected function casts(): array
    {
        return ['bands' => 'array', 'is_default' => 'boolean'];
    }

    /** @return list<array{min: float, grade: string, remark: string}> highest first */
    public function sortedBands(): array
    {
        return collect($this->bands ?? [])
            ->map(fn ($b) => ['min' => (float) ($b['min'] ?? 0), 'grade' => (string) ($b['grade'] ?? ''), 'remark' => (string) ($b['remark'] ?? '')])
            ->sortByDesc('min')
            ->values()
            ->all();
    }

    /** @return array{grade: string, remark: string} */
    public function gradeFor(float $percent): array
    {
        $bands = $this->sortedBands();

        foreach ($bands as $band) {
            if (round($percent, 2) >= $band['min']) {
                return ['grade' => $band['grade'], 'remark' => $band['remark']];
            }
        }

        $last = $bands === [] ? ['grade' => '—', 'remark' => ''] : $bands[count($bands) - 1];

        return ['grade' => $last['grade'], 'remark' => $last['remark']];
    }
}
