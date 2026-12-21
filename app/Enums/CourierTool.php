<?php

namespace App\Enums;

/**
 * The tools a courier company uses (Courier & Logistics group), the FoodTool
 * pattern: which sub-type gets which is decided in one place,
 * BusinessCategory::courierTools(). A shop asks with Shop::usesTool(), and a
 * screen behind one is routed with the shop.tool middleware (404 without it).
 *
 * This is the courier's own side of a parcel (App\Models\Consignment). A
 * shop that sends parcels through someone else's courier uses Shipment,
 * CourierKey and OnlineTool instead: the two never share records.
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them (FoodTool::Riders already owns 'riders').
 */
enum CourierTool: string
{
    /** Booking (one by one, walk-in or CSV), rate cards, tracking numbers and barcode labels. */
    case Parcels = 'parcels';
    /** A shipper asks for a pickup; a rider collects and the parcels are booked. */
    case Pickups = 'pickups';
    /** Riders with their own phone login, run sheets, proof of delivery, failed attempts and returns. */
    case Riders = 'courier_riders';
    /** COD held for shippers: rider deposits, shortages, tax withheld and shipper payouts. */
    case Cod = 'cod_payouts';
    /** Monthly invoices for shippers who pay by the month instead of out of their COD. */
    case ShipperInvoices = 'shipper_invoices';
    /** A receiver messages the tracking number on WhatsApp and gets the status back, and status updates go out. */
    case Tracking = 'parcel_tracking';
    /** Parcels for cities the courier doesn't reach, handed on to Leopards or PostEx. */
    case Forwarding = 'parcel_forwarding';
    /** Courier Network N1: parcels moving between branches in bags, scanned at every handover, and each branch's COD sent to head office. */
    case Hubs = 'parcel_hubs';
    /** Courier Network N2: branches run by their own owners, who earn a share of the charges and never hold COD. */
    case Franchises = 'parcel_franchises';
    /** Courier Network N3, and a local courier that switches it on: a login for each shipper, to see their own parcels, COD and invoices. */
    case ShipperPortal = 'shipper_portal';
    /** The same: shippers' own systems, and online sellers on HisabOKitab, book parcels with a key. */
    case ShipperApi = 'shipper_api';

    /** What only a network of branches has; a local courier's plans never list these. @return list<self> */
    public static function networkOnly(): array
    {
        return [self::Hubs, self::Franchises];
    }

    /** The shop's own switch for a tool its sub-type may turn on (BusinessCategory::optionalCourierTools). */
    public function switchColumn(): ?string
    {
        return match ($this) {
            self::ShipperPortal => 'shipper_portal_enabled',
            self::ShipperApi => 'shipper_api_enabled',
            default => null,
        };
    }
}
