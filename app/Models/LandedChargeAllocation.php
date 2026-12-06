<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A batch's share of a landed charge: what raised the stock on hand, and what its units already sold took. */
class LandedChargeAllocation extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'landed_charge_id', 'stock_in_id', 'amount', 'inventory_amount', 'sold_amount', 'remaining_at', 'cost_before', 'cost_after'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'inventory_amount' => 'decimal:2',
            'sold_amount' => 'decimal:2',
            'remaining_at' => 'decimal:3',
            'cost_before' => 'decimal:2',
            'cost_after' => 'decimal:2',
        ];
    }

    public function stockIn(): BelongsTo
    {
        return $this->belongsTo(StockIn::class)->withoutGlobalScopes();
    }
}
