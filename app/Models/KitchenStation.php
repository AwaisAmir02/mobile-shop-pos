<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** Where an item is cooked (Grill, Tandoor, Drinks): each kitchen ticket (KOT) is for one station. */
class KitchenStation extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'sort_order'];
}
