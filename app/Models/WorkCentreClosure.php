<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A day a work centre doesn't work; with no centre, the whole factory is shut. */
class WorkCentreClosure extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'work_centre_id', 'closed_on', 'reason'];

    protected function casts(): array
    {
        return ['closed_on' => 'date'];
    }

    public function workCentre(): BelongsTo
    {
        return $this->belongsTo(WorkCentre::class);
    }
}
