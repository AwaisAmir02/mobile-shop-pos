<?php

namespace App\Models\Concerns;

use LogicException;

/** A register line that is written once: never edited, never deleted (a cross-match, a transfusion reaction). */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(fn () => throw new LogicException('This record is written once and never changed.'));
        static::deleting(fn () => throw new LogicException('This record is never deleted.'));
    }
}
