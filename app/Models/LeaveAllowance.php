<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One staff member's allowance of a leave type for one year, in place of the type's own days. */
class LeaveAllowance extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'employee_id', 'leave_type_id', 'year', 'days'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'days' => 'decimal:1'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }
}
