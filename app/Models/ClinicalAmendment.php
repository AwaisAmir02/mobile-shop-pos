<?php

namespace App\Models;

use App\Enums\AuditSubject;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A dated correction to a signed clinical record, kept beside the original
 * (App\Actions\ClinicalRecords::amend). Append-only, like the stock
 * movement log: the model refuses to update or delete one.
 */
class ClinicalAmendment extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'subject_type', 'subject_id', 'field', 'before', 'after', 'reason', 'user_id'];

    protected function casts(): array
    {
        return ['subject_type' => AuditSubject::class, 'before' => 'encrypted', 'after' => 'encrypted', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Amendments are append-only.'));
        static::deleting(fn () => throw new LogicException('Amendments are append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
