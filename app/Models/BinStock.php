<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How much of a product sits in one bin (App\Actions\Bins). A row at 0 is removed. */
class BinStock extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'stock_location_id', 'product_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => QuantityCast::class];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'stock_location_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }
}
