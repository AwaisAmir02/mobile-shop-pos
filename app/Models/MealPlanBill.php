<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A meal plan's period, billed (App\Actions\MealPlanBilling). One with no
 * sale had nothing delivered in it. A cancelled sale leaves the row, so the
 * daily run never bills the period again by itself; "Bill again" does.
 */
class MealPlanBill extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'meal_plan_id', 'period', 'period_start', 'period_end', 'deliveries', 'skipped', 'sale_id'];

    protected function casts(): array
    {
        return ['period_start' => 'date', 'period_end' => 'date', 'deliveries' => 'integer', 'skipped' => 'integer'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MealPlan::class, 'meal_plan_id');
    }
}
