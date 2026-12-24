<?php

namespace App\Actions;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Models\User;
use App\Support\AuditTrail;
use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changing a hospital register line (MLC, birth, death) after it is
 * written. A blank filled in later (the police officer's name when they
 * arrive) is just logged; a value that was already there changes only as an
 * amendment with a reason, keeping what it said before (ClinicalRecords).
 */
class RegisterCorrections
{
    /**
     * @param  Model&Auditable  $record
     * @param  array<string, mixed>  $changes  locked field => new value, already validated
     * @param  array<string, string>  $labels  field => what the screen calls it
     * @return int how many fields changed
     */
    public static function apply(Model&Auditable $record, array $changes, ?string $reason, User $user, array $labels = []): int
    {
        $changes = array_intersect_key($changes, array_flip($record->lockedFields()));
        $filled = [];
        $amended = [];

        foreach ($changes as $field => $value) {
            $value = is_string($value) && trim($value) === '' ? null : $value;
            $before = self::text($record->getAttribute($field));

            if ($before === self::text($value)) {
                continue;
            }

            if ($before === null) {
                $filled[$field] = $value;
            } else {
                $amended[$field] = $value;
            }
        }

        if ($amended !== [] && trim((string) $reason) === '') {
            $names = implode(', ', array_map(fn ($f) => strtolower($labels[$f] ?? $f), array_keys($amended)));

            throw ValidationException::withMessages(['reason' => 'Say why '.$names.' '.(count($amended) === 1 ? 'is' : 'are').' being changed.']);
        }

        DB::transaction(function () use ($record, $filled, $amended, $reason, $user, $labels) {
            if ($filled !== []) {
                ClinicalRecords::amendQuietly($record, $filled);
                $names = implode(', ', array_map(fn ($f) => strtolower($labels[$f] ?? $f), array_keys($filled)));
                AuditTrail::record($record, AccessAction::Updated, 'Filled in: '.$names, $user);
            }

            foreach ($amended as $field => $value) {
                ClinicalRecords::amend($record, $field, $value, (string) $reason, $user, null, $labels[$field] ?? $field);
            }
        });

        return count($filled) + count($amended);
    }

    protected static function text(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->copy()->utc()->format('Y-m-d H:i');
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
