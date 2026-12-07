<?php

namespace App\Models;

use App\Enums\WorkOrderStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A factory's work order (Company group P2, App\Actions\WorkOrders): make a
 * quantity of a product over days. Issued materials leave stock and are held
 * as work in progress (their food_ingredient_uses rows carry work_order_id);
 * each completion is a ProductionRun with work_order_id that takes its share
 * of that work in progress into a finished batch. With a job worker the
 * materials go out to them and the finished goods come back, owing their
 * charge.
 */
class WorkOrder extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'number', 'product_id', 'quantity', 'issued_quantity', 'job_worker_id', 'status', 'due_on', 'note', 'user_id', 'issued_at', 'completed_at', 'cancelled_at', 'cancel_reason'];
    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['status' => 'planned', 'issued_quantity' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'issued_quantity' => 'decimal:3',
            'status' => WorkOrderStatus::class,
            'due_on' => 'date',
            'issued_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function jobWorker(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'job_worker_id')->withoutGlobalScopes();
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ProductionRun::class)->withoutGlobalScopes()->orderBy('id');
    }

    public function materialUses(): HasMany
    {
        return $this->hasMany(FoodIngredientUse::class)->withoutGlobalScopes()->orderBy('id');
    }

    /** MO-0007 (WO- is a write-off's). */
    public function reference(): string
    {
        return 'MO-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isCancelled(): bool
    {
        return $this->status === WorkOrderStatus::Cancelled;
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }
}
