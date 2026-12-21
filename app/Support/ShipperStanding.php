<?php

namespace App\Support;

use App\Actions\ShipperPayouts;
use App\Enums\ConsignmentStatus;
use App\Enums\ShipmentStatus;
use App\Models\Consignment;
use App\Models\ConsignmentEvent;
use App\Models\Customer;

/** What a courier tells a shipper about its own parcels and money: in the portal, the API and an online seller's account alike. */
class ShipperStanding
{
    /** COD collected for them and not paid out: here, and still on its way to head office. @return array{ready: float, coming: float, out: float} */
    public static function cod(Customer $shipper): array
    {
        $own = fn () => Consignment::withoutGlobalScopes()->where('shop_id', $shipper->shop_id)->where('customer_id', $shipper->id)->where('cod_amount', '>', 0);
        $unpaid = fn () => $own()->where('status', ConsignmentStatus::Delivered->value)->whereNull('shipper_payout_id');
        $total = round((float) $unpaid()->sum('cod_amount'), 2);
        $ready = round((float) $unpaid()->whereIn('cod_deposit_id', ShipperPayouts::arrived($shipper->shop_id))->sum('cod_amount'), 2);

        return [
            'ready' => $ready, 'coming' => round($total - $ready, 2),
            'out' => round((float) $own()->whereIn('status', [ConsignmentStatus::Booked->value, ConsignmentStatus::PickedUp->value, ConsignmentStatus::AtOffice->value, ConsignmentStatus::InTransit->value, ConsignmentStatus::OutForDelivery->value, ConsignmentStatus::Attempted->value, ConsignmentStatus::Forwarded->value])->sum('cod_amount'), 2),
        ];
    }

    /**
     * Its history as the shipper may read it. The courier's own notes name
     * riders, staff and branches, so only why a delivery failed, and who
     * took it, get through.
     *
     * @return list<array{at: \Illuminate\Support\Carbon, status: ConsignmentStatus, label: string, note: ?string}>
     */
    public static function steps(Consignment $parcel): array
    {
        $steps = [];

        foreach (ConsignmentEvent::withoutGlobalScopes()->where('consignment_id', $parcel->id)->orderBy('id')->get() as $event) {
            /** @var ConsignmentStatus $status */
            $status = $event->status;
            $note = $status === ConsignmentStatus::Attempted ? $event->note : null;

            // Being scanned from bag to bag is one step to the shipper.
            if ($steps !== [] && end($steps)['status'] === $status && $note === null) {
                continue;
            }

            $steps[] = ['at' => $event->created_at, 'status' => $status, 'label' => self::label($status), 'note' => $note];
        }

        return $steps;
    }

    /** In the shipper's words: "our office" is the courier's. */
    public static function label(ConsignmentStatus $status): string
    {
        return match ($status) {
            ConsignmentStatus::Booked => 'Booked, waiting to be collected',
            ConsignmentStatus::PickedUp => 'Collected from you',
            ConsignmentStatus::AtOffice => 'At the courier\'s office',
            ConsignmentStatus::InTransit, ConsignmentStatus::Forwarded => 'On its way to the city',
            ConsignmentStatus::Returning => 'Coming back to you',
            ConsignmentStatus::Returned => 'Returned to you',
            default => $status->label(),
        };
    }

    /** As one of an online seller's own parcels (App\Models\Shipment). A lost one stays open: the seller has to settle it with the courier. */
    public static function shipmentStatus(ConsignmentStatus $status): ShipmentStatus
    {
        return match ($status) {
            ConsignmentStatus::Booked => ShipmentStatus::Booked,
            ConsignmentStatus::OutForDelivery => ShipmentStatus::OutForDelivery,
            ConsignmentStatus::Delivered => ShipmentStatus::Delivered,
            ConsignmentStatus::Returning => ShipmentStatus::Returning,
            ConsignmentStatus::Returned => ShipmentStatus::Returned,
            ConsignmentStatus::Cancelled => ShipmentStatus::Cancelled,
            default => ShipmentStatus::InTransit,
        };
    }
}
