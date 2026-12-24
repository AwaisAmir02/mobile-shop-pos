<?php

namespace App\Actions;

use App\Enums\BedStatus;
use App\Enums\BloodComponent;
use App\Models\Bed;
use App\Models\BedStay;
use App\Models\OperationTheatre;
use App\Models\Shop;
use App\Models\Ward;
use App\Models\WardRoom;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A hospital's wards, the rooms in them (each with its daily rate) and the
 * beds in each room, plus its operation theatres. A bed's own status is
 * free, being cleaned or out of service; occupied is worked out from the
 * open stay on it, never stored, so it can't disagree with the admissions.
 * Also the hospital's flat charges: the ER consultation fee and the blood
 * bank's processing fee per component (left blank, nothing is billed).
 */
class HospitalSetup
{
    public static function saveWard(int $shopId, string $name, ?int $departmentId, ?Ward $ward = null, bool $isIcu = false): Ward
    {
        $name = self::name($name, 'wardName', 'ward');

        if (Ward::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($ward, fn ($q) => $q->whereKeyNot($ward->id))->exists()) {
            throw ValidationException::withMessages(['wardName' => $name.' is already a ward.']);
        }

        $ward ??= new Ward;
        $ward->shop_id = $shopId;
        $ward->fill(['name' => $name, 'department_id' => $departmentId, 'is_icu' => $isIcu])->save();

        return $ward;
    }

    /** An ICU or HDU charts its patients hourly with the ICU readings. */
    public static function setIcu(Ward $ward, bool $isIcu): Ward
    {
        $ward->forceFill(['is_icu' => $isIcu])->save();

        return $ward;
    }

    /** A room with $beds new beds labelled A, B, C… (or 1, 2, 3… past 26). */
    public static function addRoom(Ward $ward, string $name, float $dailyRate, int $beds): WardRoom
    {
        $name = self::name($name, 'roomName', 'room');

        if (WardRoom::withoutGlobalScopes()->where('ward_id', $ward->id)->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['roomName' => $ward->name.' already has '.$name.'.']);
        }

        return DB::transaction(function () use ($ward, $name, $dailyRate, $beds) {
            $room = new WardRoom(['ward_id' => $ward->id, 'name' => $name, 'daily_rate' => max(0, round($dailyRate, 2))]);
            $room->shop_id = $ward->shop_id;
            $room->save();

            $count = max(1, min(40, $beds));

            for ($i = 0; $i < $count; $i++) {
                self::addBed($room, $count <= 26 ? chr(65 + $i) : (string) ($i + 1));
            }

            return $room;
        });
    }

    public static function setRate(WardRoom $room, float $dailyRate): void
    {
        // New stays take the new rate; a patient already in the room keeps the rate they were admitted at.
        $room->update(['daily_rate' => max(0, round($dailyRate, 2))]);
    }

    public static function addBed(WardRoom $room, string $label): Bed
    {
        $label = mb_substr(trim($label), 0, 10);

        if ($label === '' || Bed::withoutGlobalScopes()->where('ward_room_id', $room->id)->where('label', $label)->exists()) {
            throw ValidationException::withMessages(['bedLabel' => $label === '' ? 'Give the bed a label.' : 'Bed '.$label.' is already in '.$room->name.'.']);
        }

        $bed = new Bed(['ward_room_id' => $room->id, 'label' => $label, 'status' => BedStatus::Free]);
        $bed->shop_id = $room->shop_id;
        $bed->save();

        return $bed;
    }

    /** Free after cleaning, or out of service; never while a patient is in it. */
    public static function setBedStatus(Bed $bed, BedStatus $status): void
    {
        if (BedStay::withoutGlobalScopes()->where('bed_id', $bed->id)->whereNull('to_at')->exists()) {
            throw ValidationException::withMessages(['bed' => 'A patient is in '.$bed->fullLabel().'.']);
        }

        $bed->update(['status' => $status]);
    }

    public static function saveTheatre(int $shopId, string $name, bool $active = true, ?OperationTheatre $theatre = null): OperationTheatre
    {
        $name = self::name($name, 'theatreName', 'theatre');
        $theatre ??= new OperationTheatre;
        $theatre->shop_id = $shopId;
        $theatre->fill(['name' => $name, 'is_active' => $active])->save();

        return $theatre;
    }

    protected static function name(string $name, string $key, string $what): string
    {
        $name = mb_substr(trim($name), 0, 60);

        if ($name === '') {
            throw ValidationException::withMessages([$key => 'Give the '.$what.' a name.']);
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $bloodFees  component value => fee
     */
    public static function saveCharges(Shop $shop, mixed $erFee, array $bloodFees): Shop
    {
        $fee = ['nullable', 'numeric', 'min:0', 'max:1000000'];
        validator(['er_fee' => $erFee, 'blood' => $bloodFees], ['er_fee' => $fee, 'blood' => ['array'], 'blood.*' => $fee],
            ['blood.*.numeric' => 'Give the fee as a number.'])->validate();

        $fees = collect(BloodComponent::cases())
            ->mapWithKeys(fn ($c) => [$c->value => filled($bloodFees[$c->value] ?? null) ? round((float) $bloodFees[$c->value], 2) : null])
            ->filter(fn ($v) => $v !== null && $v > 0)->all();

        $shop->forceFill(['er_fee' => filled($erFee) && (float) $erFee > 0 ? round((float) $erFee, 2) : null, 'blood_fees' => $fees ?: null])->save();

        return $shop;
    }
}
