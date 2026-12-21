<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shipper's key for the courier's booking API (docs/courier-api-v1.md). Only its hash is kept. */
class ShipperApiToken extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'name', 'token_hash', 'token_prefix', 'last_used_at', 'revoked_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScopes();
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
