<?php

namespace App\Livewire\Concerns;

use App\Enums\RetailTool;
use App\Enums\StockHoldKind;
use App\Support\StockAvailability;
use Illuminate\Support\Facades\Auth;

/**
 * The register refusing clothes put aside for another customer (layaway,
 * App\Actions\Layaways): they stay in stock until picked up, so only what's
 * free of them can be sold. Only layaways count here: a shop's other holds
 * (pending WhatsApp orders) are the online trades' check. The component
 * supplies stockPool().
 */
trait RespectsLayaways
{
    /** @param  list<array{product_id: int, quantity: mixed}>  $lines */
    protected function assertNotHeldForLayaways(array $lines): void
    {
        if (! Auth::user()->shop?->usesTool(RetailTool::Layaway)) {
            return;
        }

        StockAvailability::assertFree($lines, fn (int $productId) => "cart.{$productId}.quantity", pool: $this->stockPool(), only: [StockHoldKind::Layaway]);
    }
}
