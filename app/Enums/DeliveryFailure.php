<?php

namespace App\Enums;

/** Why a rider couldn't deliver (or hand back) a parcel. */
enum DeliveryFailure: string
{
    case NoAnswer = 'no_answer';
    case NotHome = 'not_home';
    case Postponed = 'postponed';
    case NoCash = 'no_cash';
    case WrongAddress = 'wrong_address';
    case Refused = 'refused';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::NoAnswer => 'Didn\'t answer the phone',
            self::NotHome => 'Nobody home',
            self::Postponed => 'Asked for another day',
            self::NoCash => 'Cash not ready',
            self::WrongAddress => 'Wrong or unclear address',
            self::Refused => 'Refused to take it',
            self::Other => 'Something else',
        };
    }
}
