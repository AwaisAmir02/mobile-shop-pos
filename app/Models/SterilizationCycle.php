<?php

namespace App\Models;

use App\Enums\CycleResult;
use App\Enums\SterilizationMethod;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One sterilizer load: how, on which machine, when, by whom, and whether its indicators passed. */
class SterilizationCycle extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'cycle_no', 'method', 'machine', 'run_at', 'result', 'note', 'checked_by', 'checked_at', 'user_id'];

    protected $attributes = ['result' => 'pending'];

    protected function casts(): array
    {
        return ['method' => SterilizationMethod::class, 'run_at' => 'datetime', 'result' => CycleResult::class, 'checked_at' => 'datetime'];
    }

    public function packs(): HasMany
    {
        return $this->hasMany(SterilePack::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
