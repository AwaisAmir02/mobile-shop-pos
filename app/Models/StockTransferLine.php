<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\QuantityUnit;
use App\Models\Concerns\BelongsToShop;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One product on a stock transfer: how much was sent and how much arrived. */
class StockTransferLine extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'stock_transfer_id',
        'product_id',
        'product_name',
        'unit',
        'quantity',
        'quantity_received',
        'note',
    ];

    protected $attributes = ['unit' => 'piece'];

    protected function casts(): array
    {
        return [
            'unit' => QuantityUnit::class,
            'quantity' => QuantityCast::class,
            'quantity_received' => QuantityCast::class,
        ];
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** The batches it was taken from, oldest first, and what each became at the other end. */
    public function slices(): HasMany
    {
        return $this->hasMany(StockTransferSlice::class)->orderBy('id');
    }

    public function quantityLabel(): string
    {
        return $this->unit->amount($this->quantity);
    }

    /** What didn't arrive: nothing until it is received. */
    public function shortQuantity(): int|float
    {
        return $this->quantity_received === null ? 0 : Quantity::subtract($this->quantity, $this->quantity_received);
    }
}
