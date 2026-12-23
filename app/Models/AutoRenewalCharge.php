<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One charge Safepay reported on an automatic renewal; a paid one points at the renewal bill. */
class AutoRenewalCharge extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'membership_auto_renewal_id', 'transaction_id', 'event', 'succeeded', 'sale_id'];

    protected function casts(): array
    {
        return ['succeeded' => 'boolean'];
    }
}
