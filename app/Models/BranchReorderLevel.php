<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The level a branch restocks a product at, and what it tops it up to (App\Actions\BranchLevels). */
class BranchReorderLevel extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'product_id', 'level', 'up_to'];

    protected function casts(): array
    {
        return ['level' => QuantityCast::class, 'up_to' => QuantityCast::class];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }
}
