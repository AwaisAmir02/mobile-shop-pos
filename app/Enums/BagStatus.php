<?php

namespace App\Enums;

/** Where a courier's bag is (App\Actions\CourierBags). */
enum BagStatus: string
{
    /** Open at the branch filling it. */
    case Packing = 'packing';
    /** Closed and at a branch: the one that filled it, or one it stops at on the way. */
    case Sealed = 'sealed';
    case OnTheWay = 'on_the_way';
    /** Being emptied, parcel by parcel. */
    case Opening = 'opening';
    case Emptied = 'emptied';
    /** Thrown away empty, before it went anywhere. */
    case Discarded = 'discarded';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Packing => 'Being packed',
            self::Sealed => 'Sealed',
            self::OnTheWay => 'On the way',
            self::Opening => 'Being opened',
            self::Emptied => 'Emptied',
            self::Discarded => 'Not used',
            self::Lost => 'Lost',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::OnTheWay => 'info',
            self::Opening => 'warning',
            self::Emptied => 'success',
            self::Lost => 'danger',
            default => 'neutral',
        };
    }
}
