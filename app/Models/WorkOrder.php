<?php

namespace App\Models;

use App\Enums\WorkOrderPriority;
use App\Enums\WorkOrderStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Support\BatchExpiry;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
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

    protected $fillable = [
        'shop_id', 'number', 'product_id', 'quantity', 'issued_quantity', 'job_worker_id', 'status', 'due_on', 'note', 'user_id',
        'issued_at', 'completed_at', 'cancelled_at', 'cancel_reason', 'recipe', 'parent_id',
        'planned_start', 'planned_finish', 'priority', 'sales_order_id',
    ];

    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['status' => 'planned', 'issued_quantity' => 0, 'priority' => 'normal'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'issued_quantity' => 'decimal:3',
            'status' => WorkOrderStatus::class,
            'due_on' => 'date',
            // The bill it was planned with, {product id: quantity for one}.
            'recipe' => 'array',
            // The schedule (App\Actions\WorkOrderSchedule).
            'planned_start' => 'date',
            'planned_finish' => 'date',
            'priority' => WorkOrderPriority::class,
            'issued_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    /** The order this part is made for. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id')->withoutGlobalScopes();
    }

    /** The orders for its parts. */
    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('number');
    }

    /** The customer's order it is made for. */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class)->withoutGlobalScopes();
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [WorkOrderStatus::Planned->value, WorkOrderStatus::Issued->value]);
    }

    /** When it is planned for, as short as the dates allow; null when it has none. */
    public function plannedDates(string $format = 'd M'): ?string
    {
        [$start, $finish] = [$this->planned_start?->format($format), $this->planned_finish?->format($format)];

        return match (true) {
            $start !== null && $finish !== null => $start === $finish ? $start : $start.' to '.$finish,
            $start !== null => 'From '.$start,
            $finish !== null => 'By '.$finish,
            default => null,
        };
    }

    /** Why it is behind, in a few words; null when it is on time or closed. */
    public function lateNote(?string $today = null): ?string
    {
        $today ??= BatchExpiry::today();
        $day = fn (Carbon $date) => $date->format('d M');

        return match (true) {
            ! $this->isOpen() => null,
            $this->due_on !== null && $this->due_on->toDateString() < $today => 'Overdue since '.$day($this->due_on),
            $this->planned_finish !== null && $this->planned_finish->toDateString() < $today => 'Should have finished '.$day($this->planned_finish),
            $this->status === WorkOrderStatus::Planned && $this->planned_start !== null && $this->planned_start->toDateString() < $today => 'Should have started '.$day($this->planned_start),
            $this->planned_finish !== null && $this->due_on !== null && $this->planned_finish->gt($this->due_on) => 'Finishes after it is due',
            default => null,
        };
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
