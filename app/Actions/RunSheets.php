<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\RunOutcome;
use App\Enums\RunSheetStatus;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\RunSheet;
use App\Models\RunSheetItem;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Handing parcels to a rider and taking the leftovers back (Courier group
 * C2). A rider has one open sheet at a time: parcels given to them later the
 * same day join it. A sheet closes only when every parcel on it is accounted
 * for, so none goes missing between the rider and the office.
 */
class RunSheets
{
    /** The most parcels handed over in one go. */
    public const MAX = 200;

    /** @param  list<int>  $parcelIds  parcels to deliver, and ones going back to their shipper */
    public static function dispatch(CourierRider $rider, array $parcelIds, ?int $userId): RunSheet
    {
        $ids = array_values(array_unique(array_map('intval', $parcelIds)));

        if (! $rider->is_active) {
            throw ValidationException::withMessages(['riderId' => $rider->name().' is switched off.']);
        }

        if ($ids === []) {
            throw ValidationException::withMessages(['parcels' => 'Scan or tick the parcels first.']);
        }

        if (count($ids) > self::MAX) {
            throw ValidationException::withMessages(['parcels' => 'Up to '.self::MAX.' parcels at a time.']);
        }

        return DB::transaction(function () use ($rider, $ids, $userId) {
            CourierRider::withoutGlobalScopes()->whereKey($rider->id)->lockForUpdate()->first();

            // In a network a rider carries what is at their own branch.
            $branchId = CourierNetwork::usedBy($rider->shop_id) ? $rider->homeBranchId() : null;
            $sheet = self::openFor($rider) ?? RunSheet::create([
                'shop_id' => $rider->shop_id, 'branch_id' => $branchId ?? BranchContext::current()->recordingBranchIdFor($rider->shop_id), 'courier_rider_id' => $rider->id, 'run_date' => BatchExpiry::today(), 'user_id' => $userId,
            ]);

            foreach ($ids as $id) {
                $parcel = Consignment::withoutGlobalScopes()->where('shop_id', $rider->shop_id)->whereKey($id)->lockForUpdate()->first()
                    ?? throw ValidationException::withMessages(['parcels' => 'One of these parcels isn\'t yours.']);

                if (($problem = self::problem($parcel, $branchId)) !== null) {
                    throw ValidationException::withMessages(['parcels' => $problem]);
                }

                $isReturn = $parcel->status === ConsignmentStatus::Returning;
                // The same parcel tried again on the same sheet starts over; its history keeps the first try.
                RunSheetItem::withoutGlobalScopes()->updateOrCreate(['run_sheet_id' => $sheet->id, 'consignment_id' => $parcel->id], ['shop_id' => $rider->shop_id, 'is_return' => $isReturn, 'outcome' => null, 'reason' => null, 'done_at' => null]);

                $with = ['courier_rider_id' => $rider->id, 'run_sheet_id' => $sheet->id] + ($branchId !== null ? ['current_branch_id' => $branchId] : []);

                if ($isReturn) {
                    $parcel->update($with);
                    Consignments::log($parcel, 'With '.$rider->name().', going back to the shipper', $userId);
                } else {
                    Consignments::move($parcel, ConsignmentStatus::OutForDelivery, 'With '.$rider->name(), $userId, $with + ParcelDeliveries::codeFor($parcel));
                }
            }

            ParcelDeliveries::messageOut($ids);

            return $sheet;
        });
    }

    /** Why a parcel can't be handed to a rider now, or null. $branchId: the rider's branch, in a network. */
    public static function problem(Consignment $parcel, ?int $branchId = null): ?string
    {
        if ($branchId !== null) {
            return ParcelHubs::problem($parcel, $branchId);
        }

        return match (true) {
            $parcel->run_sheet_id !== null => $parcel->tracking_number.' is already with '.($parcel->rider?->name() ?? 'a rider').'.',
            $parcel->status->canGoOut(), $parcel->status === ConsignmentStatus::Returning => null,
            default => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.',
        };
    }

    public static function openFor(CourierRider $rider): ?RunSheet
    {
        return RunSheet::withoutGlobalScopes()->where('courier_rider_id', $rider->id)->where('status', RunSheetStatus::Out->value)->first();
    }

    /** Brought back, or taken off the sheet, without anyone trying to deliver it. */
    public static function bringBack(RunSheetItem $item, ?int $userId): void
    {
        DB::transaction(function () use ($item, $userId) {
            $parcel = Consignments::locked($item->consignment()->withoutGlobalScopes()->firstOrFail());

            if ($parcel->run_sheet_id !== $item->run_sheet_id) {
                throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is no longer with the rider.']);
            }

            if ($parcel->status === ConsignmentStatus::OutForDelivery) {
                Consignments::move($parcel, ConsignmentStatus::AtOffice, 'Not tried', $userId, ['run_sheet_id' => null]);
            } else {
                $parcel->update(['run_sheet_id' => null]);
                Consignments::log($parcel, 'Brought back to the office', $userId);
            }

            self::finish($parcel, $item->run_sheet_id, RunOutcome::NotTried, null);
        });
    }

    /** The rider is back and everything is counted. Parcels they couldn't deliver are at the office again. */
    public static function close(RunSheet $sheet, ?int $userId): RunSheet
    {
        return DB::transaction(function () use ($sheet, $userId) {
            $sheet = RunSheet::withoutGlobalScopes()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();

            if (! $sheet->isOut()) {
                throw ValidationException::withMessages(['sheet' => $sheet->number().' is already closed.']);
            }

            if (($open = $sheet->items()->withoutGlobalScopes()->whereNull('outcome')->count()) > 0) {
                throw ValidationException::withMessages(['sheet' => $open === 1 ? '1 parcel is still with the rider. Say what happened to it first.' : $open.' parcels are still with the rider. Say what happened to each first.']);
            }

            Consignment::withoutGlobalScopes()->whereIn('id', $sheet->items()->withoutGlobalScopes()->where('outcome', RunOutcome::Failed->value)->select('consignment_id'))
                ->where('status', ConsignmentStatus::Attempted->value)->get()
                ->each(fn (Consignment $parcel) => Consignments::move($parcel, ConsignmentStatus::AtOffice, 'Back from '.($sheet->rider?->name() ?? 'the rider'), $userId));

            $sheet->update(['status' => RunSheetStatus::Closed, 'closed_at' => now(), 'closed_by' => $userId]);

            return $sheet;
        });
    }

    /** The outcome of a parcel on the sheet it was out on. */
    public static function finish(Consignment $parcel, ?int $sheetId, RunOutcome $outcome, ?string $reason): void
    {
        if ($sheetId !== null) {
            RunSheetItem::withoutGlobalScopes()->where('run_sheet_id', $sheetId)->where('consignment_id', $parcel->id)
                ->update(['outcome' => $outcome->value, 'reason' => $reason !== null ? mb_substr($reason, 0, 255) : null, 'done_at' => now()]);
        }
    }
}
