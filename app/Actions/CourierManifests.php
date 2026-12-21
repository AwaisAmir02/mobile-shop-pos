<?php

namespace App\Actions;

use App\Enums\BagStatus;
use App\Enums\ConsignmentStatus;
use App\Enums\ManifestStatus;
use App\Models\Consignment;
use App\Models\CourierBag;
use App\Models\CourierManifest;
use App\Models\CourierManifestItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Trips between a courier's branches (Courier Network N1): what left on
 * which vehicle, scanned in at the other end. A trip closes by itself once
 * everything on it is scanned; closing it earlier marks what isn't there as
 * missing, and a later scan anywhere finds it again.
 */
class CourierManifests
{
    public const MAX_BAGS = 200;

    /** Loose parcels on one trip; more than this belong in bags. */
    public const MAX_PARCELS = 300;

    /**
     * @param  list<int>  $bagIds  sealed bags at the sending branch
     * @param  list<int>  $parcelIds  parcels travelling loose
     * @param  array{vehicle?: ?string, driver?: ?string, driver_phone?: ?string}  $data
     */
    public static function send(int $shopId, int $fromBranchId, ?int $toBranchId, array $bagIds, array $parcelIds, array $data, ?int $userId): CourierManifest
    {
        $from = ParcelHubs::branch($shopId, $fromBranchId, 'fromBranch');
        $to = ParcelHubs::branch($shopId, $toBranchId, 'toBranch');
        $bagIds = array_values(array_unique(array_map('intval', $bagIds)));
        $parcelIds = array_values(array_unique(array_map('intval', $parcelIds)));

        if ($from->is($to)) {
            throw ValidationException::withMessages(['toBranch' => 'Choose the branch it is going to.']);
        }

        if ($bagIds === [] && $parcelIds === []) {
            throw ValidationException::withMessages(['items' => 'Tick or scan what is on it first.']);
        }

        if (count($bagIds) > self::MAX_BAGS || count($parcelIds) > self::MAX_PARCELS) {
            throw ValidationException::withMessages(['items' => 'Up to '.self::MAX_BAGS.' bags and '.self::MAX_PARCELS.' loose parcels on one trip.']);
        }

        return DB::transaction(function () use ($shopId, $from, $to, $bagIds, $parcelIds, $data, $userId) {
            $bags = CourierBag::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $bagIds)->orderBy('id')->lockForUpdate()->get();
            $parcels = Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $parcelIds)->orderBy('id')->lockForUpdate()->get();

            if ($bags->count() !== count($bagIds) || $parcels->count() !== count($parcelIds)) {
                throw ValidationException::withMessages(['items' => 'One of these isn\'t yours.']);
            }

            if (($bag = $bags->first(fn (CourierBag $bag) => $bag->status !== BagStatus::Sealed || $bag->current_branch_id !== $from->id)) !== null) {
                throw ValidationException::withMessages(['items' => 'Bag '.$bag->number.' isn\'t sealed and at '.$from->name.'.']);
            }

            foreach ($parcels as $parcel) {
                if (($problem = ParcelHubs::problem($parcel, $from->id)) !== null) {
                    throw ValidationException::withMessages(['items' => $problem]);
                }
            }

            $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
            $inBags = Consignment::withoutGlobalScopes()->whereIn('courier_bag_id', $bags->modelKeys())->pluck('id')->all();
            $manifest = CourierManifest::create([
                'shop_id' => $shopId, 'from_branch_id' => $from->id, 'to_branch_id' => $to->id, 'vehicle' => $text('vehicle', 60), 'driver' => $text('driver', 120), 'driver_phone' => $text('driver_phone', 50),
                'parcel_count' => count($inBags) + $parcels->count(), 'sent_at' => now(), 'user_id' => $userId,
            ]);
            $line = ['shop_id' => $shopId, 'courier_manifest_id' => $manifest->id, 'created_at' => now(), 'updated_at' => now()];
            CourierManifestItem::withoutGlobalScopes()->insert([
                ...$bags->map(fn (CourierBag $bag) => $line + ['courier_bag_id' => $bag->id, 'consignment_id' => null])->all(),
                ...$parcels->map(fn (Consignment $parcel) => $line + ['courier_bag_id' => null, 'consignment_id' => $parcel->id])->all(),
            ]);

            CourierBag::withoutGlobalScopes()->whereIn('id', $bags->modelKeys())->update(['status' => BagStatus::OnTheWay->value, 'current_branch_id' => null, 'courier_manifest_id' => $manifest->id]);
            Consignments::moveMany([...$inBags, ...$parcels->modelKeys()], ConsignmentStatus::InTransit, 'Left '.$from->name.' for '.$to->name.', trip '.$manifest->number(), $userId, ['current_branch_id' => null, 'courier_manifest_id' => $manifest->id]);

            return $manifest;
        });
    }

    /** Called by the scan that found it, inside its transaction. The trip closes itself with its last item. */
    public static function itemArrived(CourierManifestItem $item, int $branchId, ?int $userId): void
    {
        $item->update(['received_at' => now(), 'received_branch_id' => $branchId, 'received_by' => $userId]);
        $manifest = CourierManifest::withoutGlobalScopes()->whereKey($item->courier_manifest_id)->lockForUpdate()->first();

        if ($manifest !== null && in_array($manifest->status, [ManifestStatus::OnTheWay, ManifestStatus::Short], true) && $manifest->items()->withoutGlobalScopes()->whereNull('received_at')->doesntExist()) {
            $manifest->update(['status' => ManifestStatus::Arrived, 'closed_at' => $manifest->closed_at ?? now(), 'closed_by' => $manifest->closed_by ?? $userId]);
        }
    }

    /** The vehicle is empty: whatever wasn't scanned is missing. @return int parcels missing, in bags and loose */
    public static function close(CourierManifest $manifest, ?int $userId): int
    {
        return DB::transaction(function () use ($manifest, $userId) {
            $manifest = self::onTheWay($manifest);
            $left = $manifest->items()->withoutGlobalScopes()->whereNull('received_at')->get();
            $bagIds = $left->pluck('courier_bag_id')->filter()->all();
            $parcelIds = [...$left->pluck('consignment_id')->filter()->all(), ...Consignment::withoutGlobalScopes()->whereIn('courier_bag_id', $bagIds)->pluck('id')->all()];

            CourierBag::withoutGlobalScopes()->whereIn('id', $bagIds)->update(['missing_since' => now(), 'courier_manifest_id' => null]);
            Consignments::moveMany($parcelIds, ConsignmentStatus::InTransit, 'Not on trip '.$manifest->number().' when it reached '.$manifest->toBranch->name, $userId, ['courier_manifest_id' => null, 'missing_since' => now()]);
            $manifest->update(['status' => ManifestStatus::Short, 'closed_at' => now(), 'closed_by' => $userId]);

            return count($parcelIds);
        });
    }

    /** Recorded by mistake, or the vehicle never left. Not once anything on it was scanned in. */
    public static function cancel(CourierManifest $manifest, ?int $userId): void
    {
        DB::transaction(function () use ($manifest, $userId) {
            $manifest = self::onTheWay($manifest);
            $items = $manifest->items()->withoutGlobalScopes()->get();

            if ($items->contains(fn (CourierManifestItem $item) => $item->received_at !== null)) {
                throw ValidationException::withMessages(['manifest' => 'Part of it was already scanned in, so it can\'t be cancelled.']);
            }

            $back = ['current_branch_id' => $manifest->from_branch_id, 'courier_manifest_id' => null];
            $note = 'Trip '.$manifest->number().' didn\'t leave';

            foreach (CourierBag::withoutGlobalScopes()->whereIn('id', $items->pluck('courier_bag_id')->filter())->get() as $bag) {
                $bag->update(['status' => BagStatus::Sealed] + $back);
                // At the branch that packed it, its parcels are simply there; further on, they are still travelling.
                Consignments::moveMany(CourierBags::parcelIds($bag), $bag->from_branch_id === $manifest->from_branch_id ? ConsignmentStatus::AtOffice : ConsignmentStatus::InTransit, $note, $userId, $back);
            }

            Consignments::moveMany($items->pluck('consignment_id')->filter()->values()->all(), ConsignmentStatus::AtOffice, $note, $userId, $back);
            CourierManifestItem::withoutGlobalScopes()->where('courier_manifest_id', $manifest->id)->delete();
            $manifest->update(['status' => ManifestStatus::Cancelled, 'closed_at' => now(), 'closed_by' => $userId]);
        });
    }

    protected static function onTheWay(CourierManifest $manifest): CourierManifest
    {
        $manifest = CourierManifest::withoutGlobalScopes()->whereKey($manifest->id)->lockForUpdate()->firstOrFail();

        if ($manifest->status !== ManifestStatus::OnTheWay) {
            throw ValidationException::withMessages(['manifest' => $manifest->number().' is already '.mb_strtolower($manifest->status->label()).'.']);
        }

        return $manifest;
    }
}
