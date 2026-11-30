<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A bakery's production entry (App\Actions\ProductionRuns): a quantity of a
 * finished product made in-house from its recipe. Its ingredients leave
 * stock and the finished batch (a StockIn row with production_run_id and no
 * vendor) comes in at what they cost, with its own expiry date.
 */
class ProductionRun extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'product_id', 'quantity', 'made_on', 'expiry_date', 'total_cost', 'shortfall_cost', 'note', 'user_id', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason'];

    protected $attributes = ['status' => 'active', 'total_cost' => 0, 'shortfall_cost' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'made_on' => 'date',
            'expiry_date' => 'date',
            'total_cost' => 'decimal:2',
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

    public function isCancelled(): bool
    {
        return $this->status === RecordStatus::Cancelled;
    }
}
