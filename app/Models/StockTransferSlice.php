<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The part of a transfer line one sending batch gave (stock_in_id), at that
 * batch's cost, and the batch it became at the receiving branch
 * (received_stock_in_id): a split of it, or the branch's opening stock when it
 * came out of opening stock. A cancelled transfer puts it back into stock_in_id.
 */
class StockTransferSlice extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'stock_transfer_line_id',
        'stock_in_id',
        'quantity',
        'cost_price',
        'received_stock_in_id',
        'quantity_received',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => QuantityCast::class,
            'cost_price' => 'decimal:2',
            'quantity_received' => QuantityCast::class,
        ];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(StockTransferLine::class, 'stock_transfer_line_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockIn::class, 'stock_in_id')->withoutGlobalScopes();
    }

    public function receivedBatch(): BelongsTo
    {
        return $this->belongsTo(StockIn::class, 'received_stock_in_id')->withoutGlobalScopes();
    }

    public function value(): float
    {
        return $this->cost_price !== null ? Quantity::money($this->cost_price, $this->quantity) : 0.0;
    }

    public function receivedValue(): float
    {
        return $this->cost_price !== null && $this->quantity_received !== null ? Quantity::money($this->cost_price, $this->quantity_received) : 0.0;
    }
}
