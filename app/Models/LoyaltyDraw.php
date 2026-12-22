<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How many points of one earned lot a redemption, expiry or take-back used. */
class LoyaltyDraw extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'entry_id', 'earn_id', 'points'];

    protected function casts(): array
    {
        return ['points' => 'integer'];
    }

    public function earn(): BelongsTo
    {
        return $this->belongsTo(LoyaltyEntry::class, 'earn_id')->withoutGlobalScopes();
    }
}
