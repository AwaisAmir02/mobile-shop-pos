<?php

namespace App\Models;

use App\Enums\CateringItemKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A dish (portions per head, a menu item's recipe if it has one) or a fixed extra on a catering option. */
class CateringOptionItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'catering_option_id', 'kind', 'menu_item_id', 'name', 'portions_per_head', 'amount', 'sort_order'];

    protected function casts(): array
    {
        return ['kind' => CateringItemKind::class, 'portions_per_head' => 'decimal:3', 'amount' => 'decimal:2'];
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
