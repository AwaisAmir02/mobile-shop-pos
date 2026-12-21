<?php

namespace App\Models;

use App\Enums\ManifestStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One trip from one branch to another: a vehicle, its driver, and every bag and loose parcel on it (App\Actions\CourierManifests). */
class CourierManifest extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'from_branch_id', 'to_branch_id', 'vehicle', 'driver', 'driver_phone', 'status', 'parcel_count', 'sent_at', 'user_id', 'closed_at', 'closed_by'];

    protected $attributes = ['status' => 'on_the_way'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope(['from_branch_id', 'to_branch_id']));
    }

    protected function casts(): array
    {
        return ['status' => ManifestStatus::class, 'sent_at' => 'datetime', 'closed_at' => 'datetime', 'parcel_count' => 'integer'];
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withoutGlobalScopes();
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withoutGlobalScopes();
    }

    public function items(): HasMany
    {
        return $this->hasMany(CourierManifestItem::class)->orderBy('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function number(): string
    {
        return self::numberOf($this->id);
    }

    public static function numberOf(int $id): string
    {
        return 'MF-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }
}
