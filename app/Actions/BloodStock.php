<?php

namespace App\Actions;

use App\Enums\BloodComponent;
use App\Enums\BloodDiscardReason;
use App\Enums\BloodGroup;
use App\Enums\BloodUnitStatus;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\User;
use App\Support\DoseSchedule;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The blood bank's shelf: units received screened from a regional centre or
 * another bank, units thrown away (with the reason, never deleted), and the
 * units that could go to a request. Donations add units through BloodDonors;
 * requests, cross-matches and issues are BloodBank's.
 */
class BloodStock
{
    /** @return array<string, list<mixed>> */
    public static function receiveRules(): array
    {
        return [
            'unit_no' => ['required', 'string', 'max:30'],
            'component' => ['required', Rule::enum(BloodComponent::class)],
            'blood_group' => ['required', Rule::enum(BloodGroup::class)],
            'volume_ml' => ['nullable', 'integer', 'min:10', 'max:600'],
            'expires_at' => ['required', 'date'],
            'received_from' => ['required', 'string', 'max:100'],
        ];
    }

    /** A screened unit received from a regional blood centre or another bank, straight onto the shelf. */
    public static function receive(int $shopId, array $fields, User $user): BloodUnit
    {
        $data = validator($fields, self::receiveRules())->validate();
        $expires = Carbon::parse($data['expires_at'], DoseSchedule::TIMEZONE)->endOfDay()->utc();

        if ($expires->isPast()) {
            throw ValidationException::withMessages(['expires_at' => 'That unit has expired.']);
        }

        if (BloodUnit::withoutGlobalScopes()->where('shop_id', $shopId)->where('unit_no', trim($data['unit_no']))->exists()) {
            throw ValidationException::withMessages(['unit_no' => 'A unit with this number is already in the bank.']);
        }

        $unit = new BloodUnit([
            'unit_no' => trim($data['unit_no']),
            'component' => $data['component'],
            'blood_group' => $data['blood_group'],
            'volume_ml' => $data['volume_ml'] ?? null,
            'expires_at' => $expires,
            'status' => BloodUnitStatus::Available,
            'received_from' => trim($data['received_from']),
            'user_id' => $user->id,
        ]);
        $unit->shop_id = $shopId;
        $unit->save();

        return $unit;
    }

    /** Throws a unit away, with the reason; one issued to a patient comes back through BloodBank::returnUnit() instead. */
    public static function discard(BloodUnit $unit, BloodDiscardReason $reason, ?string $note, User $user): BloodUnit
    {
        if (in_array($unit->status, [BloodUnitStatus::Issued, BloodUnitStatus::Discarded], true)) {
            throw ValidationException::withMessages(['unit' => 'This unit is '.mb_strtolower($unit->status->label()).'.']);
        }

        if ($reason === BloodDiscardReason::Other && trim((string) $note) === '') {
            throw ValidationException::withMessages(['discardNote' => 'Say why it is thrown away.']);
        }

        $unit->forceFill(['status' => BloodUnitStatus::Discarded, 'reserved_request_id' => null, 'discard_reason' => $reason,
            'discard_note' => mb_substr(trim((string) $note), 0, 200) ?: null, 'discarded_at' => now(), 'discarded_by' => $user->id])->save();

        return $unit;
    }

    /** Every unit on the shelf past its expiry, thrown away at once. */
    public static function discardExpired(int $shopId, User $user): int
    {
        return BloodUnit::withoutGlobalScopes()->where('shop_id', $shopId)
            ->whereIn('status', [BloodUnitStatus::Quarantine->value, BloodUnitStatus::Available->value, BloodUnitStatus::Reserved->value])
            ->where('expires_at', '<=', now())
            ->update(['status' => BloodUnitStatus::Discarded->value, 'reserved_request_id' => null, 'discard_reason' => BloodDiscardReason::Expired->value,
                'discarded_at' => now(), 'discarded_by' => $user->id]);
    }

    /**
     * For a screen: units that could go to this request now, best first: held for it,
     * then the patient's own group, then the soonest to expire.
     *
     * @return Collection<int, BloodUnit>
     */
    public static function candidates(BloodRequest $request, int $limit = 40): Collection
    {
        $patient = $request->patient_group;

        return BloodUnit::query()->usable()->where('component', $request->component->value)->whereNotNull('blood_group')
            ->where(fn ($q) => $q->where('status', BloodUnitStatus::Available->value)->orWhere('reserved_request_id', $request->id))
            ->orderBy('expires_at')->limit($limit)->get()
            ->filter(fn (BloodUnit $u) => $patient === null || $u->blood_group->suits($patient, $request->component))
            ->sortBy(fn (BloodUnit $u) => [$u->reserved_request_id === $request->id ? 0 : 1, $u->blood_group === $patient ? 0 : 1, $u->expires_at->getTimestamp()])
            ->values();
    }
}
