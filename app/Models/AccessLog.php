<?php

namespace App\Models;

use App\Enums\AccessAction;
use App\Enums\AuditSubject;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of the access log (App\Support\AuditTrail). Append-only: the
 * model refuses to update or delete a row, so nothing in the app can rewrite
 * the trail. Rows go only when their shop is deleted (the foreign key).
 */
class AccessLog extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['shop_id', 'user_id', 'actor', 'action', 'subject_type', 'subject_id', 'about_type', 'about_id', 'detail', 'ip'];

    protected function casts(): array
    {
        return [
            'action' => AccessAction::class,
            'subject_type' => AuditSubject::class,
            'about_type' => AuditSubject::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The access log is append-only.'));
        static::deleting(fn () => throw new LogicException('The access log is append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
