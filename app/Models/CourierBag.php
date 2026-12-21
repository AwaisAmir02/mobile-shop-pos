<?php

namespace App\Models;

use App\Enums\BagStatus;
use App\Enums\ManifestStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A sealed sack of parcels going from one branch to another under one number (App\Actions\CourierBags). */
class CourierBag extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'number', 'from_branch_id', 'to_branch_id', 'current_branch_id', 'courier_manifest_id', 'seal_number', 'status', 'missing_since', 'user_id', 'sealed_at', 'opened_at', 'opened_by'];

    protected $attributes = ['status' => 'packing'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope(['from_branch_id', 'to_branch_id', 'current_branch_id']));
    }

    protected function casts(): array
    {
        return ['status' => BagStatus::class, 'missing_since' => 'datetime', 'sealed_at' => 'datetime', 'opened_at' => 'datetime'];
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withoutGlobalScopes();
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withoutGlobalScopes();
    }

    public function currentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'current_branch_id')->withoutGlobalScopes();
    }

    public function items(): HasMany
    {
        return $this->hasMany(CourierBagItem::class)->orderBy('id');
    }

    /** Has it ever left the branch that packed it? */
    public function hasTravelled(): bool
    {
        return CourierManifestItem::withoutGlobalScopes()->where('courier_bag_id', $this->id)
            ->whereHas('manifest', fn ($q) => $q->where('status', '!=', ManifestStatus::Cancelled->value))->exists();
    }
}
