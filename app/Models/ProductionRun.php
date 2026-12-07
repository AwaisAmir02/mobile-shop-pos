<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A production entry, a bakery's or a factory's (App\Actions\ProductionRuns):
 * a quantity of a finished product made in-house from its recipe (bill of
 * materials). Its ingredients leave stock and the finished batch (a StockIn
 * row with production_run_id and no vendor) comes in at what they cost plus
 * the conversion cost (labour and overhead), with its own expiry date. A
 * factory's rejects (rejected_quantity) stay out of the batch.
 */
class ProductionRun extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'product_id', 'work_order_id', 'quantity', 'rejected_quantity', 'made_on', 'expiry_date', 'total_cost', 'conversion_cost', 'outside_charge', 'shortfall_cost', 'note', 'user_id', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason'];
    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['status' => 'active', 'total_cost' => 0, 'shortfall_cost' => 0, 'rejected_quantity' => 0, 'conversion_cost' => 0, 'outside_charge' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'rejected_quantity' => 'decimal:3',
            'made_on' => 'date',
            'expiry_date' => 'date',
            'total_cost' => 'decimal:2',
            'conversion_cost' => 'decimal:2',
            'outside_charge' => 'decimal:2',
            'shortfall_cost' => 'decimal:2',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): HasOne
    {
        return $this->hasOne(StockIn::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class)->withoutGlobalScopes();
    }

    public function rejects(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionReject::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function isCancelled(): bool
    {
        return $this->status === RecordStatus::Cancelled;
    }
}
