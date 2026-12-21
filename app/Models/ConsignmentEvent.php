<?php

namespace App\Models;

use App\Enums\ConsignmentStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing that happened to a parcel. Added to, never changed or deleted. */
class ConsignmentEvent extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'consignment_id', 'status', 'note', 'user_id'];

    protected function casts(): array
    {
        return ['status' => ConsignmentStatus::class];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('A parcel\'s history is never changed: add a new line.'));
        static::deleting(fn () => throw new \LogicException('A parcel\'s history is never deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
