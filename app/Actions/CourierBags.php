<?php

namespace App\Actions;

use App\Enums\BagStatus;
use App\Enums\ConsignmentStatus;
use App\Models\Consignment;
use App\Models\CourierBag;
use App\Models\CourierBagItem;
use App\Models\CourierManifestItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bags of parcels between a courier's branches (Courier Network N1). Parcels
 * are scanned in, the bag is sealed, and from then on one scan of the bag
 * stands for everything in it, through as many branches as it passes. At the
 * end each parcel is scanned out; one that isn't there is missing from that
 * moment, with the bag it should have been in on its history.
 */
class CourierBags
{
    private const DUPLICATE_KEY = 1062;

    /** The most parcels in one bag. */
    public const MAX = 300;

    public static function find(int $shopId, string $number): ?CourierBag
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $number));

        return preg_match('/^BAG\d{8}$/', $clean) === 1 ? CourierBag::withoutGlobalScopes()->where('shop_id', $shopId)->where('number', $clean)->first() : null;
    }

    public static function start(int $shopId, int $fromBranchId, ?int $toBranchId, ?int $userId): CourierBag
    {
        $from = ParcelHubs::branch($shopId, $fromBranchId, 'fromBranch');
        $to = ParcelHubs::branch($shopId, $toBranchId, 'toBranch');

        if ($from->is($to)) {
            throw ValidationException::withMessages(['toBranch' => 'Choose the branch it is going to.']);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => CourierBag::create(['shop_id' => $shopId, 'number' => 'BAG'.random_int(10000000, 99999999), 'from_branch_id' => $from->id, 'to_branch_id' => $to->id, 'current_branch_id' => $from->id, 'user_id' => $userId]));
            } catch (QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== self::DUPLICATE_KEY || $attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    public static function add(CourierBag $bag, Consignment $parcel, ?int $userId): Consignment
    {
        return DB::transaction(function () use ($bag, $parcel, $userId) {
            $bag = self::locked($bag, BagStatus::Packing);
            $parcel = Consignments::locked($parcel);

            if ($parcel->courier_bag_id === $bag->id) {
                throw ValidationException::withMessages(['scan' => $parcel->tracking_number.' is already in this bag.']);
            }

            if (($problem = ParcelHubs::problem($parcel, $bag->from_branch_id)) !== null) {
                throw ValidationException::withMessages(['scan' => $problem]);
            }

            if ($bag->items()->withoutGlobalScopes()->count() >= self::MAX) {
                throw ValidationException::withMessages(['scan' => 'A bag holds up to '.self::MAX.' parcels. Seal this one and start another.']);
            }

            CourierBagItem::withoutGlobalScopes()->updateOrCreate(['courier_bag_id' => $bag->id, 'consignment_id' => $parcel->id], ['shop_id' => $bag->shop_id, 'received_at' => null]);

            return Consignments::move($parcel, self::settled($parcel), 'In bag '.$bag->number.' for '.$bag->toBranch->name, $userId, ['courier_bag_id' => $bag->id, 'current_branch_id' => $bag->from_branch_id]);
        });
    }

    public static function takeOut(CourierBag $bag, Consignment $parcel, ?int $userId): void
    {
        DB::transaction(function () use ($bag, $parcel, $userId) {
            $bag = self::locked($bag, BagStatus::Packing);
            $parcel = Consignments::locked($parcel);

            if ($parcel->courier_bag_id !== $bag->id) {
                return;
            }

            CourierBagItem::withoutGlobalScopes()->where('courier_bag_id', $bag->id)->where('consignment_id', $parcel->id)->delete();
            $parcel->update(['courier_bag_id' => null]);
            Consignments::log($parcel, 'Taken out of bag '.$bag->number, $userId);
        });
    }

    public static function seal(CourierBag $bag, ?string $sealNumber): CourierBag
    {
        return DB::transaction(function () use ($bag, $sealNumber) {
            $bag = self::locked($bag, BagStatus::Packing);

            if ($bag->items()->withoutGlobalScopes()->doesntExist()) {
                throw ValidationException::withMessages(['seal' => 'Scan at least one parcel into it first.']);
            }

            $bag->update(['status' => BagStatus::Sealed, 'sealed_at' => now(), 'seal_number' => filled($sealNumber) ? mb_substr(trim($sealNumber), 0, 40) : null]);

            return $bag;
        });
    }

    /** Before it has gone anywhere: open again to add or take out a parcel. */
    public static function unseal(CourierBag $bag): CourierBag
    {
        return DB::transaction(function () use ($bag) {
            $bag = self::locked($bag, BagStatus::Sealed);

            if ($bag->hasTravelled()) {
                throw ValidationException::withMessages(['bag' => 'This bag has already travelled. Open it instead and scan its parcels out.']);
            }

            $bag->update(['status' => BagStatus::Packing, 'sealed_at' => null, 'seal_number' => null]);

            return $bag;
        });
    }

    /** An empty bag nobody needs. */
    public static function discard(CourierBag $bag): void
    {
        DB::transaction(function () use ($bag) {
            $bag = self::locked($bag, BagStatus::Packing);

            if ($bag->items()->withoutGlobalScopes()->exists()) {
                throw ValidationException::withMessages(['bag' => 'Take its parcels out first.']);
            }

            $bag->update(['status' => BagStatus::Discarded]);
        });
    }

    /** Scanned at a branch: its last stop, or one on the way. */
    public static function arrive(CourierBag $bag, int $branchId, ?int $userId): CourierBag
    {
        return DB::transaction(function () use ($bag, $branchId, $userId) {
            $bag = CourierBag::withoutGlobalScopes()->whereKey($bag->id)->lockForUpdate()->firstOrFail();

            if (! in_array($bag->status, [BagStatus::OnTheWay, BagStatus::Sealed], true)) {
                throw ValidationException::withMessages(['scan' => 'Bag '.$bag->number.' is '.mb_strtolower($bag->status->label()).'.']);
            }

            if ($bag->status === BagStatus::Sealed && $bag->current_branch_id === $branchId) {
                throw ValidationException::withMessages(['scan' => 'Bag '.$bag->number.' is already scanned in here.']);
            }

            $item = CourierManifestItem::withoutGlobalScopes()->where('courier_bag_id', $bag->id)->whereNull('received_at')->latest('id')->first();
            $bag->update(['status' => BagStatus::Sealed, 'current_branch_id' => $branchId, 'courier_manifest_id' => null, 'missing_since' => null]);
            Consignments::moveMany(self::parcelIds($bag), ConsignmentStatus::InTransit, 'Reached '.ParcelHubs::branchName($branchId).' in bag '.$bag->number, $userId, ['current_branch_id' => $branchId, 'courier_manifest_id' => null, 'missing_since' => null]);

            if ($item !== null) {
                CourierManifests::itemArrived($item, $branchId, $userId);
            }

            return $bag;
        });
    }

    /** The seal is cut: from here its parcels are scanned out one by one. */
    public static function open(CourierBag $bag, int $branchId, ?int $userId): CourierBag
    {
        return DB::transaction(function () use ($bag, $branchId, $userId) {
            $bag = self::locked($bag, BagStatus::Sealed);

            if ($bag->current_branch_id !== $branchId) {
                throw ValidationException::withMessages(['bag' => 'Scan the bag in here first.']);
            }

            if ($bag->from_branch_id === $branchId && ! $bag->hasTravelled()) {
                throw ValidationException::withMessages(['bag' => 'This bag hasn\'t gone anywhere yet. Press Unseal to change what is in it.']);
            }

            $bag->update(['status' => BagStatus::Opening, 'opened_at' => now(), 'opened_by' => $userId]);

            return $bag;
        });
    }

    /** @return string what to tell whoever is scanning */
    public static function scanOut(CourierBag $bag, string $number, ?int $userId): string
    {
        return DB::transaction(function () use ($bag, $number, $userId) {
            $bag = self::locked($bag, BagStatus::Opening);
            $parcel = Consignments::find($bag->shop_id, $number) ?? throw ValidationException::withMessages(['scan' => 'No parcel has the number '.mb_substr(trim($number), 0, 40).'.']);
            $item = CourierBagItem::withoutGlobalScopes()->where('courier_bag_id', $bag->id)->where('consignment_id', $parcel->id)->first();

            // In the sack but not on its list: it is here all the same.
            if ($item === null) {
                $parcel = ParcelHubs::arrive($parcel, $bag->current_branch_id, $userId);

                return $parcel->tracking_number.' wasn\'t on this bag\'s list. It is scanned in here.';
            }

            if ($item->received_at !== null) {
                throw ValidationException::withMessages(['scan' => $parcel->tracking_number.' is already scanned out.']);
            }

            $parcel = Consignments::locked($parcel);
            $item->update(['received_at' => now()]);
            $parcel = Consignments::move($parcel, self::settled($parcel), 'Out of bag '.$bag->number.' at '.$bag->currentBranch->name, $userId, ['courier_bag_id' => null, 'current_branch_id' => $bag->current_branch_id]);

            if ($bag->items()->withoutGlobalScopes()->whereNull('received_at')->doesntExist()) {
                $bag->update(['status' => BagStatus::Emptied]);
            }

            return $parcel->tracking_number.': '.ParcelHubs::nextStep($parcel, $bag->current_branch_id);
        });
    }

    /** Everything in it was scanned; what wasn't is missing. @return int how many */
    public static function finish(CourierBag $bag, ?int $userId): int
    {
        return DB::transaction(function () use ($bag, $userId) {
            $bag = self::locked($bag, BagStatus::Opening);
            $missing = $bag->items()->withoutGlobalScopes()->whereNull('received_at')->pluck('consignment_id')->all();
            Consignments::moveMany($missing, ConsignmentStatus::InTransit, 'Not in bag '.$bag->number.' when it was opened at '.$bag->currentBranch->name, $userId, ['courier_bag_id' => null, 'current_branch_id' => null, 'missing_since' => now()]);
            $bag->update(['status' => BagStatus::Emptied]);

            return count($missing);
        });
    }

    /** A missing bag nobody expects to find: every parcel in it is lost. */
    public static function markLost(CourierBag $bag, ?int $userId, ?string $note): void
    {
        if (blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what happened to it.']);
        }

        DB::transaction(function () use ($bag, $userId, $note) {
            $bag = self::locked($bag, BagStatus::OnTheWay);

            if ($bag->missing_since === null) {
                throw ValidationException::withMessages(['note' => 'It is still on its way. Close the trip at the other end first.']);
            }

            foreach (Consignment::withoutGlobalScopes()->whereIn('id', self::parcelIds($bag))->get() as $parcel) {
                Consignments::markLost($parcel, $userId, 'Bag '.$bag->number.': '.trim($note));
            }

            $bag->update(['status' => BagStatus::Lost]);
        });
    }

    /** @return list<int> the parcels in it now */
    public static function parcelIds(CourierBag $bag): array
    {
        return Consignment::withoutGlobalScopes()->where('courier_bag_id', $bag->id)->orderBy('id')->pluck('id')->all();
    }

    /** At a branch: "Going back" stays that, anything else is at our office. */
    protected static function settled(Consignment $parcel): ConsignmentStatus
    {
        return $parcel->status === ConsignmentStatus::Returning ? ConsignmentStatus::Returning : ConsignmentStatus::AtOffice;
    }

    protected static function locked(CourierBag $bag, BagStatus $needs): CourierBag
    {
        $bag = CourierBag::withoutGlobalScopes()->whereKey($bag->id)->lockForUpdate()->firstOrFail();

        if ($bag->status !== $needs) {
            throw ValidationException::withMessages(['bag' => 'Bag '.$bag->number.' is '.mb_strtolower($bag->status->label()).'.']);
        }

        return $bag;
    }
}
