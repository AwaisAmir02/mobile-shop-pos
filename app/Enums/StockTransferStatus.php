<?php

namespace App\Enums;

/**
 * Where a stock transfer between branches stands (Round B, B2; decision Q2: no
 * approval step). A draft moves nothing. Sending takes the stock out of the
 * sending branch's batches at once: on its way it is sellable nowhere. Receiving
 * puts it into the receiving branch. Cancelling is possible until it is received.
 */
enum StockTransferStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'On its way',
            self::Received => 'Received',
            self::Cancelled => 'Cancelled',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Draft => 'default',
            self::Sent => 'warning',
            self::Received => 'success',
            self::Cancelled => 'default',
        };
    }

    /** A draft can be cancelled outright; a sent transfer gives its stock back to the sender. Never once received. */
    public function canBeCancelled(): bool
    {
        return $this === self::Draft || $this === self::Sent;
    }
}
