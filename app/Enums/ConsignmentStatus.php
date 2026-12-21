<?php

namespace App\Enums;

/** Where a courier's parcel is (App\Models\Consignment), from booking to the door or back to its shipper. */
enum ConsignmentStatus: string
{
    case Booked = 'booked';
    /** Collected from the shipper, on its way to the office. */
    case PickedUp = 'picked_up';
    case AtOffice = 'at_office';
    /** On its way between two of the courier's branches, or in a sealed bag at one of them (Courier Network). */
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    /** The rider tried and couldn't deliver: it goes out again or back to the shipper. */
    case Attempted = 'attempted';
    /** Handed to Leopards or PostEx for a city the courier doesn't reach. */
    case Forwarded = 'forwarded';
    case Delivered = 'delivered';
    case Returning = 'returning';
    case Returned = 'returned';
    case Lost = 'lost';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Booked => 'Booked',
            self::PickedUp => 'Picked up',
            self::AtOffice => 'At our office',
            self::InTransit => 'Between our branches',
            self::OutForDelivery => 'Out for delivery',
            self::Attempted => 'Not delivered yet',
            self::Forwarded => 'With partner courier',
            self::Delivered => 'Delivered',
            self::Returning => 'Going back to shipper',
            self::Returned => 'Returned to shipper',
            self::Lost => 'Lost or damaged',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Delivered => 'success',
            self::OutForDelivery, self::Forwarded, self::InTransit => 'info',
            self::Attempted, self::Returning => 'warning',
            self::Lost, self::Cancelled => 'danger',
            default => 'neutral',
        };
    }

    /** Nothing more happens to it. */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Returned, self::Lost, self::Cancelled], true);
    }

    /** It can be given to a rider (or a partner courier) now. */
    public function canGoOut(): bool
    {
        return in_array($this, [self::Booked, self::PickedUp, self::AtOffice, self::Attempted], true);
    }

    /** Its details and price can still change: nobody has set out with it. */
    public function canEdit(): bool
    {
        return in_array($this, [self::Booked, self::PickedUp, self::AtOffice], true);
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => ! $s->isFinal())));
    }
}
