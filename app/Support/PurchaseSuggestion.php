<?php

namespace App\Support;

use App\Models\Product;
use App\Models\Vendor;

/**
 * One line of the purchase suggestions list (App\Actions\PurchaseSuggestions):
 * a product to buy, how much and from whom, and why. Only ever worked out.
 */
final class PurchaseSuggestion
{
    /**
     * @param  list<array{reference: string, kind: string, quantity: int|float, url: ?string}>  $needs  what open orders still need of it
     */
    public function __construct(
        public readonly Product $product,
        public readonly ?Vendor $vendor,
        public readonly bool $vendorIsUsual,
        public readonly int|float $level,
        public readonly bool $levelIsSet,
        public readonly int|float $stock,
        public readonly int|float $onOrder,
        public readonly array $needs,
        public readonly int|float $suggested,
        public readonly ?float $cost,
    ) {}

    /** What all the open orders together still need. */
    public function demand(): int|float
    {
        return Quantity::sum(array_column($this->needs, 'quantity'));
    }

    /** Stock plus what is on order doesn't even cover the orders. */
    public function isShort(): bool
    {
        return Quantity::compare(Quantity::add($this->stock, $this->onOrder), $this->demand()) < 0;
    }

    /** The suggested quantity at the last cost, or null when there's no cost to go by. */
    public function estimate(): ?float
    {
        return $this->cost !== null ? Quantity::money($this->cost, $this->suggested) : null;
    }
}
