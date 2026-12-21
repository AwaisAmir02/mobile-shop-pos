<?php

namespace App\Models;

use App\Enums\RunSheetStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The parcels one rider is out with (App\Actions\RunSheets). A rider has at most one open. */
class RunSheet extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'courier_rider_id', 'run_date', 'status', 'user_id', 'closed_at', 'closed_by'];

    protected $attributes = ['status' => 'out'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['status' => RunSheetStatus::class, 'run_date' => 'date', 'closed_at' => 'datetime'];
    }

    public function rider(): BelongsTo
    {
        return $this->belongsTo(CourierRider::class, 'courier_rider_id')->withoutGlobalScopes();
    }

    public function items(): HasMany
    {
        return $this->hasMany(RunSheetItem::class)->orderBy('id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function number(): string
    {
        return 'RS-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function isOut(): bool
    {
        return $this->status === RunSheetStatus::Out;
    }
}
