<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of a product's routing (App\Actions\Routings): where it is done, and how long. Costing never reads it. */
class RoutingStep extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'product_id', 'work_centre_id', 'position', 'name', 'setup_minutes', 'minutes_per_unit'];

    protected function casts(): array
    {
        return ['setup_minutes' => 'float', 'minutes_per_unit' => 'float'];
    }

    public function workCentre(): BelongsTo
    {
        return $this->belongsTo(WorkCentre::class);
    }

    /** Minutes for $units: setup once, then each unit. */
    public function minutesFor(int|float $units): float
    {
        return round($this->setup_minutes + $this->minutes_per_unit * $units, 2);
    }
}
