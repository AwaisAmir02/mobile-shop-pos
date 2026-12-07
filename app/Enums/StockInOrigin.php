<?php

namespace App\Enums;

/**
 * Where a batch (stock_ins row) came from, when it isn't a document of its own.
 * Null is every batch received the usual way: a stock-in, a goods receipt, an
 * adjustment, production or a buyback, each told apart by its own columns.
 */
enum StockInOrigin: string
{
    /**
     * A branch's opening stock: what was typed on a product (form, quick-create,
     * import) or carried in from before batches. One per product per branch, no
     * cost or price of its own: it follows the product's, and sells after every
     * received batch, exactly as that stock always did (App\Actions\OpeningStock).
     */
    case Opening = 'opening';

    /**
     * Split off another branch's batch by a stock transfer (StockTransfers::receive):
     * the same stock, so it keeps that batch's cost, price, stock date, expiry
     * and batch number, and parent_stock_in_id points at it. Nothing was bought:
     * no vendor, nothing owed, and the transfer posts its value, not StockInBuilder.
     * Never in a list of purchases or stock-ins (StockIn::received()).
     */
    case Transfer = 'transfer';

    /**
     * Sold at one branch and returned at another (Round B, B3; decision Q7): the
     * returning branch takes it into its own stock as a split of the batch it was
     * sold from, same cost and dates, like a transfer's. The return posts its value.
     */
    case Returned = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'Opening stock',
            self::Transfer => 'Transferred in',
            self::Returned => 'Returned at this branch',
        };
    }

    /**
     * Batches split off another (a transfer's, a cross-branch return's): they
     * carry its cost, so valuation counts them like received batches.
     *
     * @return list<string>
     */
    public static function splitValues(): array
    {
        return [self::Transfer->value, self::Returned->value];
    }
}
