<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A courier company's rider (App\Actions\CourierRiders): one of its staff
 * (Employee, which holds their pay and advances), and the login they open
 * their parcels with, if any. Not the Food group's riders, who are plain
 * employees taking bills out.
 */
class CourierRider extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'employee_id', 'user_id', 'vehicle', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function runSheets(): HasMany
    {
        return $this->hasMany(RunSheet::class);
    }

    public function consignments(): HasMany
    {
        return $this->hasMany(Consignment::class);
    }

    /** The branch they work from: their staff record's, where their cash and advances count too. */
    public function homeBranchId(): int
    {
        return $this->employee?->branch_id ?? $this->branch_id ?? CourierNetwork::headOfficeId($this->shop_id);
    }

    public function name(): string
    {
        return (string) $this->employee?->name;
    }

    /** The working rider this login belongs to, or null. */
    public static function forUser(?User $user): ?self
    {
        return $user === null || $user->shop_id === null ? null : self::withoutGlobalScopes()->where('shop_id', $user->shop_id)->where('user_id', $user->id)->where('is_active', true)->first();
    }
}
