<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop moved to another plan from the admin move tool (App\Services\Billing\PlanMoveService). */
class PlanMove extends Model
{
    protected $fillable = [
        'shop_id',
        'from_plan_id',
        'from_plan_name',
        'to_plan_id',
        'to_plan_name',
        'old_price',
        'new_price',
        'kept_price',
        'moved_by',
    ];

    protected function casts(): array
    {
        return [
            'old_price' => 'decimal:2',
            'new_price' => 'decimal:2',
            'kept_price' => 'boolean',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function movedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
