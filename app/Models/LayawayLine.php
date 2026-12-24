<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product held on a layaway, at the price agreed when it was put aside. */
class LayawayLine extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'layaway_id', 'product_id', 'product_name', 'quantity', 'unit_price'];

    protected function casts(): array
    {
        return ['quantity' => QuantityCast::class, 'unit_price' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function lineTotal(): float
    {
        return Quantity::money($this->unit_price, $this->quantity);
    }
}
