<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product, or one product in one bin, on a stock count; counted stays null until someone counts it. */
class StockCountLine extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'stock_count_id', 'product_id', 'stock_location_id', 'expected', 'counted'];

    protected function casts(): array
    {
        return ['expected' => QuantityCast::class, 'counted' => QuantityCast::class];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(StockLocation::class, 'stock_location_id')->withoutGlobalScopes();
    }
}
