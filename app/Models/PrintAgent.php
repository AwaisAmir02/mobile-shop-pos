<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A print agent installed on one of the shop's computers (Food group P2,
 * agent/windows). It calls out to us with its token to take print jobs; we
 * never call it. Only the token's hash is kept.
 */
class PrintAgent extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'token_hash', 'token_prefix', 'last_seen_at', 'version', 'revoked_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** Checked in within the last two minutes. */
    public function isOnline(): bool
    {
        return $this->revoked_at === null && $this->last_seen_at !== null && $this->last_seen_at->greaterThan(now()->subMinutes(2));
    }
}
