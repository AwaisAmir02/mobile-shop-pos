<?php

namespace App\Enums;

/** What happened to a customer's points (App\Actions\LoyaltyPoints). */
enum LoyaltyEntryType: string
{
    /** Earned on a sale: a lot that keeps what is left of it. */
    case Earn = 'earn';
    /** Spent on a sale, through its Loyalty points payment. */
    case Redeem = 'redeem';
    /** Left over past its expiry date, written off by the daily task. */
    case Expire = 'expire';
    /** Taken back because the sale earning them shrank: a return, an edit, or the sale cancelled. */
    case TakeBack = 'take_back';

    public function label(): string
    {
        return match ($this) {
            self::Earn => 'Earned',
            self::Redeem => 'Used',
            self::Expire => 'Expired',
            self::TakeBack => 'Taken back',
        };
    }

    /** Entries that take points out draw them from earned lots. */
    public function draws(): bool
    {
        return $this !== self::Earn;
    }
}
