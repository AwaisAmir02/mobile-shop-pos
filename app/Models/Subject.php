<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A subject the school teaches (English, Maths, Physics), with the pass mark
 * for its papers. In a college that runs semesters it is also a course: a
 * code (CS-101) and its credit hours.
 */
class Subject extends Model
{
    use BelongsToShop;

    public const DEFAULT_PASS_PERCENT = 33;

    protected $fillable = ['shop_id', 'name', 'code', 'pass_percent', 'credit_hours', 'sort_order'];

    protected $attributes = ['pass_percent' => self::DEFAULT_PASS_PERCENT, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['pass_percent' => 'decimal:2', 'credit_hours' => 'decimal:1', 'sort_order' => 'integer'];
    }

    /** "CS-101 Programming", or the name alone. */
    public function courseLabel(): string
    {
        return trim(($this->code ? $this->code.' ' : '').$this->name);
    }

    public function creditHours(): float
    {
        return round((float) $this->credit_hours, 1);
    }
}
