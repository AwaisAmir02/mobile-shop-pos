<?php

namespace App\Models;

use App\Enums\LeaveStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Leave asked for: a type, from and to (or half of one day), and the decision. */
class LeaveRequest extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'employee_id', 'leave_type_id', 'from_date', 'to_date', 'half_day', 'days', 'reason', 'status', 'requested_by',
        'decided_by', 'decided_at', 'decision_note'];

    protected $attributes = ['status' => 'pending', 'half_day' => false];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'half_day' => 'boolean',
            'days' => 'decimal:1',
            'status' => LeaveStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /** Approved leave that covers any of $from to $to. */
    public function scopeApprovedBetween(Builder $query, string $from, string $to): void
    {
        $query->where('status', LeaveStatus::Approved->value)->whereDate('from_date', '<=', $to)->whereDate('to_date', '>=', $from);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
