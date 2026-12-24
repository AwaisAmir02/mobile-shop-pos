<?php

namespace App\Enums;

/** Where a buyer's confirmation of an online or social order stands (App\Actions\OrderConfirmations). */
enum OrderConfirmationStatus: string
{
    case Asked = 'asked';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Asked => 'Waiting for the buyer',
            self::Confirmed => 'Buyer confirmed',
            self::Cancelled => 'Buyer cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Asked => 'info',
            self::Confirmed => 'success',
            self::Cancelled => 'danger',
        };
    }
}
