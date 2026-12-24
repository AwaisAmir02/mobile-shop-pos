<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A day a meal plan doesn't deliver: the customer is away, or asked for none. */
class MealPlanSkip extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'meal_plan_id', 'skip_on', 'reason', 'user_id'];

    protected function casts(): array
    {
        return ['skip_on' => 'date'];
    }
}
