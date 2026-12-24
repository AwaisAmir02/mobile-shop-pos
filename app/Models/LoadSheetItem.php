<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product on a van (App\Actions\LoadSheets::vanStock): what went out on it and what was counted back in. */
class LoadSheetItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'load_sheet_id', 'product_id', 'product_name', 'loaded', 'returned'];

    protected function casts(): array
    {
        return ['loaded' => QuantityCast::class, 'returned' => QuantityCast::class];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
