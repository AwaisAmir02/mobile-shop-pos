<?php

namespace App\Actions;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Models\ClinicalAmendment;
use App\Models\User;
use App\Support\AuditTrail;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Signing and amending clinical records (visits, prescriptions, lab orders,
 * discharge summaries). Signing locks the record's clinical fields
 * (Concerns\GuardsSignedRecord); after that a change is an amendment: a
 * dated row with the value before and after, who made it and why, while the
 * record itself shows the current value. The original is the first
 * amendment's "before", so nothing is ever lost.
 */
class ClinicalRecords
{
    protected static int $amending = 0;

    public static function isAmending(): bool
    {
        return self::$amending > 0;
    }

    /**
     * Signs a record: the signed_at column (summary_signed_at for a discharge
     * summary) and who signed it, with any other change that goes with it
     * (a visit's status), then the access log.
     */
    public static function sign(Model&Auditable $record, User $user, array $also = [], string $column = 'signed_at', string $byColumn = 'signed_by'): void
    {
        if ($record->getAttribute($column) !== null) {
            throw ValidationException::withMessages(['record' => 'This is already signed.']);
        }

        $record->forceFill([$column => now(), $byColumn => $user->id] + $also)->save();

        AuditTrail::record($record, AccessAction::Signed, null, $user);
    }

    /** Changes one locked field of a signed record, keeping what it said before. */
    public static function amend(Model&Auditable $record, string $field, mixed $value, string $reason, User $user, ?Model $target = null, ?string $label = null): ClinicalAmendment
    {
        $target ??= $record;
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why it is being corrected.']);
        }

        if (! in_array($field, $target->lockedFields(), true) || ! $target->wasLocked()) {
            throw ValidationException::withMessages(['field' => 'Only a signed record is amended; edit it while it is open.']);
        }

        // Only this one field changes, from what is saved: an unsaved edit on the model must never ride along.
        $target->discardChanges();
        $before = self::asText($target->getAttribute($field));
        $after = self::asText($value);

        if ($before === $after) {
            throw ValidationException::withMessages(['value' => 'That is what it already says.']);
        }

        return DB::transaction(function () use ($record, $target, $field, $value, $before, $after, $reason, $user, $label) {
            $amendment = new ClinicalAmendment([
                'subject_type' => $record->auditSubject(),
                'subject_id' => $record->getKey(),
                'field' => mb_substr($label ?? $field, 0, 60),
                'before' => $before,
                'after' => $after,
                'reason' => mb_substr($reason, 0, 255),
                'user_id' => $user->id,
            ]);
            $amendment->shop_id = $record->getAttribute('shop_id');
            $amendment->save();

            self::$amending++;

            try {
                $target->forceFill([$field => $value === '' ? null : $value])->save();
            } finally {
                self::$amending--;
            }

            AuditTrail::record($record, AccessAction::Amended, $label ?? $field, $user);

            return $amendment;
        });
    }

    /**
     * Saves a change that follows from an amendment just made (a result's
     * flag after its value), without an amendment row of its own.
     */
    public static function amendQuietly(Model $target, array $changes): void
    {
        self::$amending++;

        try {
            $target->discardChanges();
            $target->forceFill($changes)->save();
        } finally {
            self::$amending--;
        }
    }

    /** @return Collection<int, ClinicalAmendment> */
    public static function amendments(Model&Auditable $record): Collection
    {
        return ClinicalAmendment::withoutGlobalScopes()->with('user:id,name')
            ->where('shop_id', $record->getAttribute('shop_id'))
            ->where('subject_type', $record->auditSubject()->value)->where('subject_id', $record->getKey())
            ->orderBy('id')->get();
    }

    protected static function asText(mixed $value): ?string
    {
        // A date stays a date; a time of day (a death, a birth) keeps its time, so a corrected time counts as a change.
        if ($value instanceof CarbonInterface) {
            return $value->format('H:i:s') === '00:00:00' ? $value->toDateString() : $value->copy()->utc()->format('Y-m-d H:i');
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
