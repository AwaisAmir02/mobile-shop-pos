<?php

namespace App\Enums;

/** A WhatsApp message a courier can have sent when a parcel moves (CourierSetting::updates, SendParcelMessage). Each is off until switched on. */
enum ParcelUpdate: string
{
    case ReceiverOut = 'receiver_out';
    case ReceiverAttempted = 'receiver_attempted';
    case ReceiverDelivered = 'receiver_delivered';
    case ShipperAttempted = 'shipper_attempted';
    case ShipperReturning = 'shipper_returning';
    case ShipperDelivered = 'shipper_delivered';

    public function label(): string
    {
        return match ($this) {
            self::ReceiverOut => 'It is out for delivery, with the cash to keep ready',
            self::ReceiverAttempted => 'We couldn\'t deliver it, and why',
            self::ReceiverDelivered => 'It was delivered, and who took it',
            self::ShipperAttempted => 'We couldn\'t deliver it, and why',
            self::ShipperReturning => 'It is on its way back to them',
            self::ShipperDelivered => 'It was delivered',
        };
    }

    public function status(): ConsignmentStatus
    {
        return match ($this) {
            self::ReceiverOut => ConsignmentStatus::OutForDelivery,
            self::ReceiverAttempted, self::ShipperAttempted => ConsignmentStatus::Attempted,
            self::ReceiverDelivered, self::ShipperDelivered => ConsignmentStatus::Delivered,
            self::ShipperReturning => ConsignmentStatus::Returning,
        };
    }

    public function toShipper(): bool
    {
        return in_array($this, [self::ShipperAttempted, self::ShipperReturning, self::ShipperDelivered], true);
    }
}
