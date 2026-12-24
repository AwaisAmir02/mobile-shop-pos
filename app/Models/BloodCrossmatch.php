<?php

namespace App\Models;

use App\Enums\CrossmatchResult;
use App\Models\Concerns\AppendOnly;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A cross-match of one unit against a request's patient: written once, by whoever did it at the bench. */
class BloodCrossmatch extends Model
{
    use AppendOnly, BelongsToShop;

    protected $fillable = ['shop_id', 'blood_request_id', 'blood_unit_id', 'result', 'method', 'done_at', 'user_id'];

    protected function casts(): array
    {
        return ['result' => CrossmatchResult::class, 'done_at' => 'datetime'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(BloodUnit::class, 'blood_unit_id')->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
