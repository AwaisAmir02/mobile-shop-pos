<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\CourierBag;
use App\Models\CourierManifestItem;
use App\Models\Shop;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Parcels at a network's branches (Courier Network N1): where each one is,
 * and scanning it in when it reaches one. Every branch is a hub. A parcel is
 * at the branch that scanned it last; what is really in someone's hand wins
 * over what a list expected, so a parcel nobody announced is still taken in,
 * and its history says so.
 *
 * A parcel on its way back to its shipper keeps the status "Going back"
 * the whole way; any other one is "Between our branches" while it travels.
 */
class ParcelHubs
{
    /**
     * One scan at a branch's door, of a bag or a parcel.
     *
     * @return array{message: string, bag: ?CourierBag, parcel: ?Consignment}
     */
    public static function scan(Shop $shop, string $number, int $branchId, ?int $userId): array
    {
        $bag = CourierBags::find($shop->id, $number);

        if ($bag !== null) {
            $bag = CourierBags::arrive($bag, $branchId, $userId);

            return ['bag' => $bag, 'parcel' => null, 'message' => 'Bag '.$bag->number.' is here'.($bag->to_branch_id === $branchId ? '. Open it to scan its parcels out.' : ', on its way to '.$bag->toBranch->name.'.')];
        }

        $parcel = Consignments::find($shop->id, $number) ?? throw ValidationException::withMessages(['scan' => 'No parcel or bag has the number '.mb_substr(trim($number), 0, 40).'.']);
        $parcel = self::arrive($parcel, $branchId, $userId);

        return ['bag' => null, 'parcel' => $parcel, 'message' => $parcel->tracking_number.' is here: '.self::nextStep($parcel, $branchId)];
    }

    /** A parcel scanned in at a branch, whatever was expected of it. */
    public static function arrive(Consignment $parcel, int $branchId, ?int $userId): Consignment
    {
        return DB::transaction(function () use ($parcel, $branchId, $userId) {
            $parcel = Consignments::locked($parcel);
            $travelling = $parcel->courier_manifest_id !== null || $parcel->missing_since !== null;
            $elsewhere = $travelling || $parcel->branchHoldingIt() !== $branchId;
            $here = in_array($parcel->status, [ConsignmentStatus::AtOffice, ConsignmentStatus::Returning], true);

            if ($parcel->courier_bag_id !== null) {
                throw ValidationException::withMessages(['scan' => $parcel->tracking_number.' is in bag '.$parcel->bag?->number.'. Scan the bag, open it, then scan its parcels out.']);
            }

            $canArrive = $parcel->run_sheet_id === null && ($here ? $elsewhere : in_array($parcel->status, [ConsignmentStatus::Booked, ConsignmentStatus::PickedUp, ConsignmentStatus::Attempted, ConsignmentStatus::InTransit], true));

            if (! $canArrive) {
                throw ValidationException::withMessages(['scan' => $parcel->tracking_number.' is '.($parcel->run_sheet_id !== null ? 'with a rider' : mb_strtolower($parcel->status->label())).'.']);
            }

            $note = ($here && ! $travelling ? 'Arrived without being on a trip: ' : 'Scanned in: ').self::branchName($branchId);
            $item = CourierManifestItem::withoutGlobalScopes()->where('consignment_id', $parcel->id)->whereNull('received_at')->latest('id')->first();
            $parcel = Consignments::move($parcel, $parcel->status === ConsignmentStatus::Returning ? ConsignmentStatus::Returning : ConsignmentStatus::AtOffice, $note, $userId, ['current_branch_id' => $branchId, 'courier_manifest_id' => null, 'missing_since' => null]);

            if ($item !== null) {
                CourierManifests::itemArrived($item, $branchId, $userId);
            }

            return $parcel;
        });
    }

    /**
     * Why a parcel can't leave this branch now (into a bag, onto a trip or
     * with a rider), or null. A parcel nobody has scanned in yet has no known
     * place, so it is wherever it is being scanned.
     */
    public static function problem(Consignment $parcel, int $branchId): ?string
    {
        $scannedIn = ! in_array($parcel->status, [ConsignmentStatus::Booked, ConsignmentStatus::PickedUp], true);

        return match (true) {
            $parcel->courier_bag_id !== null => $parcel->tracking_number.' is in bag '.$parcel->bag?->number.'.',
            $parcel->courier_manifest_id !== null => $parcel->tracking_number.' is on trip '.$parcel->manifest?->number().'. Scan it in first.',
            $parcel->missing_since !== null => $parcel->tracking_number.' was missing. Scan it in first.',
            $parcel->run_sheet_id !== null => $parcel->tracking_number.' is with '.($parcel->rider?->name() ?? 'a rider').'.',
            ! $parcel->status->canGoOut() && $parcel->status !== ConsignmentStatus::Returning => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.',
            $scannedIn && $parcel->branchHoldingIt() !== $branchId => $parcel->tracking_number.' was last scanned at '.self::branchName($parcel->branchHoldingIt()).'. Scan it in here first.',
            default => null,
        };
    }

    /**
     * Before a step at a branch's counter (collected there, given to a
     * partner courier, sent or handed back): the parcel must be at a branch,
     * not in a bag or on the road, and for someone who works at one branch
     * only, at theirs. $anyBranch: a decision that doesn't need the parcel in hand.
     */
    public static function assertHere(Consignment $parcel, string $field = 'parcel', bool $anyBranch = false): void
    {
        if (! CourierNetwork::usedBy($parcel->shop_id)) {
            return;
        }

        $own = $anyBranch ? null : BranchContext::current()->restrictedBranchId();

        if (($problem = self::problem($parcel, $own ?? $parcel->branchHoldingIt() ?? 0)) !== null) {
            throw ValidationException::withMessages([$field => $problem]);
        }
    }

    /** The branch a parcel has to get to: the one that delivers it, or the one that booked it when it is going back. */
    public static function goesTo(Consignment $parcel): ?int
    {
        return $parcel->status === ConsignmentStatus::Returning ? $parcel->branch_id : ($parcel->destination_branch_id ?? $parcel->branch_id);
    }

    public static function nextStep(Consignment $parcel, int $branchId): string
    {
        $to = self::goesTo($parcel);

        return match (true) {
            $to !== null && $to !== $branchId => 'send it on to '.self::branchName($to).'.',
            $parcel->status === ConsignmentStatus::Returning => 'give it back to '.$parcel->sender_name.'.',
            default => 'ready to go out in '.$parcel->city_name.'.',
        };
    }

    /** @throws ValidationException unless $branchId is one of the shop's working branches */
    public static function branch(int $shopId, ?int $branchId, string $field): Branch
    {
        return Branch::withoutGlobalScopes()->where('shop_id', $shopId)->active()->find((int) $branchId)
            ?? throw ValidationException::withMessages([$field => 'Choose one of your branches.']);
    }

    public static function branchName(?int $branchId): string
    {
        return (string) (Branch::withoutGlobalScopes()->whereKey($branchId)->value('name') ?? 'another branch');
    }
}
