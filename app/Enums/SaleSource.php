<?php

namespace App\Enums;

enum SaleSource: string
{
    case InStore = 'in_store';
    case WhatsApp = 'whatsapp';
    case Social = 'social';
    case Online = 'online';
    /** O6: an order imported from Daraz Seller Center. */
    case Daraz = 'daraz';
    /** A school's monthly fee voucher (App\Actions\FeeVouchers): listed on Fee Vouchers, not Sales. */
    case FeeVoucher = 'fee_voucher';
    /** A food bill: a share of a food order or a collected cake order (Food group). */
    case FoodOrder = 'food_order';
    /** Food group P2: an order from foodpanda, billed when its rider picks it up. */
    case Foodpanda = 'foodpanda';
    /** Courier group: a courier's charges, on a walk-in's receipt, a shipper's payout or their monthly invoice. */
    case Courier = 'courier';

    public function label(): string
    {
        return match ($this) {
            self::InStore => 'In-store',
            self::WhatsApp => 'WhatsApp',
            self::Social => 'Social',
            self::Online => 'Online store',
            self::Daraz => 'Daraz',
            self::FeeVoucher => 'Fee voucher',
            self::FoodOrder => 'Food order',
            self::Foodpanda => 'foodpanda',
            self::Courier => 'Courier charges',
        };
    }

    /**
     * Listed on reports only once a shop has sales from it, so a shop that has
     * never sold on Daraz (or billed fees) sees the same rows it always did.
     */
    public function listedOnlyWhenUsed(): bool
    {
        return in_array($this, [self::Daraz, self::FeeVoucher, self::FoodOrder, self::Foodpanda, self::Courier], true);
    }
}
