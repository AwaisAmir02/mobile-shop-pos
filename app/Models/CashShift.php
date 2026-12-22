<?php

namespace App\Models;

use App\Enums\CashShiftStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One cashier's time at the counter: opened with a float, closed with a
 * count. What should be there is worked out from the money they recorded
 * while it was open (App\Actions\CashShifts).
 */
class CashShift extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = [
        'shop_id',
        'branch_id',
        'user_id',
        'bucket',
        'opening_float',
        'opened_at',
        'status',
        'closed_at',
        'closed_by',
        'expected',
        'counted',
        'difference',
        'money_entry_id',
        'note',
    ];

    protected $attributes = ['status' => 'open', 'opening_float' => 0];

    /** A shift report lists every branch's shifts for whoever may read it; the branch only says where it was. */
    public static function appliesBranchScope(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'opening_float' => 'decimal:2',
            'expected' => 'decimal:2',
            'counted' => 'decimal:2',
            'difference' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'status' => CashShiftStatus::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function moneyEntry(): BelongsTo
    {
        return $this->belongsTo(MoneyEntry::class)->withoutGlobalScopes();
    }

    public function isOpen(): bool
    {
        return $this->status === CashShiftStatus::Open;
    }

    public function number(): string
    {
        return 'SH-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }
}
