<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A chart entry (a dose, vitals, a note) is written once and never edited
 * or deleted. One entered in error is struck out with a reason: it stays on
 * the chart, crossed out, with who struck it out and when, and the right
 * one is entered again. Striking out is the only change a saved entry takes.
 * A shop purge goes through the database, not the models.
 */
trait StrikesOut
{
    public const STRIKE_FIELDS = ['voided_at', 'voided_by', 'void_reason', 'updated_at'];

    public static function bootStrikesOut(): void
    {
        static::updating(function (self $entry) {
            $changed = array_diff(array_keys($entry->getDirty()), self::STRIKE_FIELDS);

            if ($changed !== [] || $entry->getOriginal('voided_at') !== null) {
                throw new LogicException('A chart entry is never edited: strike it out and enter it again.');
            }
        });

        static::deleting(fn () => throw new LogicException('A chart entry is never deleted: strike it out.'));
    }

    public function isStruckOut(): bool
    {
        return $this->voided_at !== null;
    }

    /** Entries still standing: not struck out. */
    public function scopeStanding(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('voided_at'));
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }
}
