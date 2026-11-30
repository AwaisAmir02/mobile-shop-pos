<?php

namespace App\Models;

use App\Enums\FoodOrderStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A table on the floor (T1, Family 3, Roof 2), per branch. Free or taken is worked out from its open order. */
class DiningTable extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = ['shop_id', 'branch_id', 'name', 'area', 'seats', 'sort_order', 'is_active', 'qr_token'];

    protected $hidden = ['qr_token'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['seats' => 'integer', 'is_active' => 'boolean'];
    }

    /** The order sitting at it now, if any. */
    public function openOrder(): ?FoodOrder
    {
        return FoodOrder::where('dining_table_id', $this->id)->where('status', FoodOrderStatus::Open->value)->latest('id')->first();
    }
}
