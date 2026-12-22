<?php

namespace App\Models;

use App\Enums\StockCountStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A count of a branch's stock (App\Actions\StockCounts): what was there, set right when it is posted. */
class StockCount extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'number', 'status', 'blind', 'note', 'user_id', 'posted_at', 'posted_by', 'cancelled_at'];

    protected function casts(): array
    {
        return ['status' => StockCountStatus::class, 'blind' => 'boolean', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class)->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function reference(): string
    {
        return 'SC-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }
}
