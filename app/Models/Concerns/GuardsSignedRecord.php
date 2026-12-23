<?php

namespace App\Models\Concerns;

use App\Actions\ClinicalRecords;
use LogicException;

/**
 * A signed clinical record can't be edited silently: once it was locked
 * (signed) before this save, any change to one of its locked fields is
 * refused unless it comes through ClinicalRecords::amend, which keeps the
 * original beside the correction. The model says which fields are locked
 * (lockedFields) and whether it was locked before the change (wasLocked).
 * Deleting a locked record is refused too; a shop purge goes through the
 * database, not the models.
 */
trait GuardsSignedRecord
{
    /** @return list<string> */
    abstract public function lockedFields(): array;

    /** Locked before the change being saved, so the save that signs it still goes through. */
    abstract public function wasLocked(): bool;

    public static function bootGuardsSignedRecord(): void
    {
        static::updating(function (self $record) {
            if (ClinicalRecords::isAmending() || ! $record->wasLocked()) {
                return;
            }

            $touched = array_values(array_intersect(array_keys($record->getDirty()), $record->lockedFields()));

            if ($touched !== []) {
                throw new LogicException('A signed record can only be amended ('.implode(', ', $touched).').');
            }
        });

        static::deleting(function (self $record) {
            if (! ClinicalRecords::isAmending() && $record->wasLocked()) {
                throw new LogicException('A signed record can\'t be deleted.');
            }
        });
    }
}
