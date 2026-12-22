<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bin, rack or shelf inside a branch (App\Actions\Bins), known by its code. */
class StockLocation extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'code', 'name', 'archived_at'];

    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(BinStock::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function label(): string
    {
        return $this->name ? $this->code.' · '.$this->name : $this->code;
    }
}
