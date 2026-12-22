<?php

namespace App\Enums;

/** What became of goods rejected on arrival. They never entered stock and are never owed. */
enum RejectedGoodsStatus: string
{
    case AwaitingReturn = 'awaiting_return';
    case Returned = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::AwaitingReturn => 'To go back',
            self::Returned => 'Sent back',
        };
    }
}
