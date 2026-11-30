<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A subject the school teaches (English, Maths, Physics), with the pass mark for its papers. */
class Subject extends Model
{
    use BelongsToShop;

    public const DEFAULT_PASS_PERCENT = 33;

    protected $fillable = ['shop_id', 'name', 'pass_percent', 'sort_order'];

    protected $attributes = ['pass_percent' => self::DEFAULT_PASS_PERCENT, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['pass_percent' => 'decimal:2', 'sort_order' => 'integer'];
    }
}
