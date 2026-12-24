<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A workout plan (and optional diet note) a trainer gave a member. The newest by start date is the current one. */
class WorkoutPlan extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'employee_id', 'title', 'starts_on', 'workout', 'diet', 'user_id'];

    protected function casts(): array
    {
        return ['starts_on' => 'date'];
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }
}
