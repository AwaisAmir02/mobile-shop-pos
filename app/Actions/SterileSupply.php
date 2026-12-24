<?php

namespace App\Actions;

use App\Enums\CycleResult;
use App\Enums\SterilizationMethod;
use App\Models\OperationTheatre;
use App\Models\SterilePack;
use App\Models\SterileSet;
use App\Models\SterilizationCycle;
use App\Models\User;
use App\Models\Ward;
use App\Support\DoseSchedule;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The sterile supply department (CSSD): what was sterilized, when, by whom,
 * and where it went. A load's sets become packs, sterile for the set's shelf
 * days once the load's indicators pass; a failed load's packs never go out.
 * A pack is sent to a ward or an operation theatre and comes back to be
 * processed again.
 */
class SterileSupply
{
    /** @param  array<string, mixed>  $fields  code, name, contents, shelf_days, is_active */
    public static function saveSet(int $shopId, array $fields, ?SterileSet $set = null): SterileSet
    {
        $data = validator($fields, [
            'code' => ['required', 'string', 'max:30', Rule::unique('sterile_sets', 'code')->where('shop_id', $shopId)->ignore($set?->id)],
            'name' => ['required', 'string', 'max:100'],
            'contents' => ['nullable', 'string', 'max:500'],
            'shelf_days' => ['required', 'integer', 'min:1', 'max:365'],
            'is_active' => ['boolean'],
        ], ['code.unique' => 'Another set has this tag code.'])->validate();

        $set ??= new SterileSet;
        $set->fill($data);
        $set->shop_id = $shopId;
        $set->save();

        return $set;
    }

    /**
     * Records a sterilizer load and the sets in it.
     *
     * @param  list<int>  $setIds
     */
    public static function runCycle(int $shopId, SterilizationMethod $method, ?string $machine, ?string $runAt, array $setIds, User $user): SterilizationCycle
    {
        $at = filled($runAt) ? Carbon::parse($runAt, DoseSchedule::TIMEZONE)->utc() : now();

        if ($at->isFuture()) {
            throw ValidationException::withMessages(['runAt' => 'That time hasn\'t come yet.']);
        }

        $sets = SterileSet::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->whereIn('id', array_map('intval', $setIds))->get();

        if ($sets->isEmpty()) {
            throw ValidationException::withMessages(['setIds' => 'Choose the sets in this load.']);
        }

        $out = SterilePack::withoutGlobalScopes()->whereIn('sterile_set_id', $sets->modelKeys())->whereNotNull('issued_at')->whereNull('returned_at')
            ->with('set:id,code')->get();

        if ($out->isNotEmpty()) {
            throw ValidationException::withMessages(['setIds' => 'Still out, not returned: '.$out->pluck('set.code')->join(', ').'.']);
        }

        return DB::transaction(function () use ($shopId, $method, $machine, $at, $sets, $user) {
            $cycle = new SterilizationCycle(['method' => $method, 'machine' => mb_substr(trim((string) $machine), 0, 60) ?: null, 'run_at' => $at, 'user_id' => $user->id]);
            $cycle->shop_id = $shopId;
            $cycle->cycle_no = RegisterNumbers::next(SterilizationCycle::class, 'cycle_no', 'ST', $shopId);
            $cycle->save();

            foreach ($sets as $set) {
                $pack = new SterilePack(['sterilization_cycle_id' => $cycle->id, 'sterile_set_id' => $set->id,
                    'sterile_until' => $at->copy()->timezone(DoseSchedule::TIMEZONE)->addDays($set->shelf_days)->toDateString()]);
                $pack->shop_id = $shopId;
                $pack->save();
            }

            return $cycle;
        });
    }

    /** The load's indicators read: passed releases its packs, failed keeps them back to run again. */
    public static function check(SterilizationCycle $cycle, CycleResult $result, ?string $note, User $user): SterilizationCycle
    {
        if ($cycle->result !== CycleResult::Pending) {
            throw ValidationException::withMessages(['result' => 'This load has been checked.']);
        }

        if ($result === CycleResult::Pending) {
            throw ValidationException::withMessages(['result' => 'Did it pass or fail?']);
        }

        if ($result === CycleResult::Failed && trim((string) $note) === '') {
            throw ValidationException::withMessages(['note' => 'Say what failed.']);
        }

        $cycle->forceFill(['result' => $result, 'note' => mb_substr(trim((string) $note), 0, 200) ?: null, 'checked_by' => $user->id, 'checked_at' => now()])->save();

        return $cycle;
    }

    /** Sends a sterile pack to a ward, a theatre, or somewhere named. */
    public static function issue(SterilePack $pack, ?int $wardId, ?int $theatreId, ?string $elsewhere, User $user): SterilePack
    {
        $pack->loadMissing('cycle');

        if ($pack->cycle->result !== CycleResult::Passed) {
            throw ValidationException::withMessages(['pack' => 'Its load hasn\'t passed its check.']);
        }

        if ($pack->issued_at !== null) {
            throw ValidationException::withMessages(['pack' => 'This pack has already gone out.']);
        }

        if (self::superseded($pack)) {
            throw ValidationException::withMessages(['pack' => 'This set has been through a newer load: send that pack instead.']);
        }

        if ($pack->sterile_until->lt(now(DoseSchedule::TIMEZONE)->startOfDay())) {
            throw ValidationException::withMessages(['pack' => 'This pack is past its sterile date: process it again.']);
        }

        $ward = $wardId ? Ward::withoutGlobalScopes()->where('shop_id', $pack->shop_id)->find($wardId) : null;
        $theatre = $theatreId ? OperationTheatre::withoutGlobalScopes()->where('shop_id', $pack->shop_id)->find($theatreId) : null;
        $elsewhere = mb_substr(trim((string) $elsewhere), 0, 100) ?: null;

        if (count(array_filter([$ward, $theatre, $elsewhere])) !== 1) {
            throw ValidationException::withMessages(['destination' => 'Send it to one ward, theatre or place.']);
        }

        $pack->forceFill(['ward_id' => $ward?->id, 'operation_theatre_id' => $theatre?->id, 'issued_to' => $elsewhere, 'issued_at' => now(), 'issued_by' => $user->id])
            ->save();

        return $pack;
    }

    /** A later load of the same set replaces any pack of it still on the shelf. */
    public static function superseded(SterilePack $pack): bool
    {
        return SterilePack::withoutGlobalScopes()->where('sterile_set_id', $pack->sterile_set_id)->where('id', '>', $pack->id)->exists();
    }

    /** The pack came back used (or unopened): the set is ready for its next load. */
    public static function returned(SterilePack $pack): SterilePack
    {
        if ($pack->issued_at === null || $pack->returned_at !== null) {
            throw ValidationException::withMessages(['pack' => 'This pack isn\'t out.']);
        }

        $pack->forceFill(['returned_at' => now()])->save();

        return $pack;
    }
}
