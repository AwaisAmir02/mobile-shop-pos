<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A delivery platform's item code matched to a menu item, so its next orders match by themselves (App\Actions\PlatformOrders). */
class StoreMenuMapping extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'store_connection_id', 'external_sku', 'menu_item_id'];
}
