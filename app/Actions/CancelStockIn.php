<?php

namespace App\Actions;

use App\Enums\RecordStatus;
use App\Enums\RevisionAction;
use App\Enums\StockMovementKind;
use App\Models\ModuleRevision;
use App\Models\Product;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Models\StockIn;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancelStockIn
{
    /**
     * @return array{entry: StockIn, reversed: bool}
     */
    public static function handle(StockIn $entry, ?int $userId, ?string $reason = null, bool $fromGrn = false, bool $fromBuyback = false): array
    {
        return DB::transaction(function () use ($entry, $userId, $reason, $fromGrn, $fromBuyback) {
            $entry = StockIn::withoutGlobalScope(ExcludesCancelledScope::class)->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->isCancelled()) {
                throw new \RuntimeException('This stock-in entry has already been cancelled.');
            }

            if ($entry->isOpening()) {
                throw ValidationException::withMessages(['cancelReason' => 'This is the opening stock the product was added with, not a stock-in. Use Adjust stock on the product to change it.']);
            }

            if ($entry->isTransferred()) {
                throw ValidationException::withMessages(['cancelReason' => 'This stock came from another branch on a transfer, not a stock-in, so it can be changed only by sending it back on a new transfer.']);
            }

            if ($entry->origin === \App\Enums\StockInOrigin::Returned) {
                throw ValidationException::withMessages(['cancelReason' => 'This stock came back on a return at this branch, not a stock-in. Cancel the return instead.']);
            }

            // A bakery's own production: undone from Production, which gives its ingredients back.
            if ($entry->production_run_id !== null) {
                throw ValidationException::withMessages(['cancelReason' => 'This stock was made in-house. Undo it from Production instead, so its ingredients go back to stock.']);
            }

            // Company group P2: import charges were spread into it; they come out first.
            if ((float) $entry->landed_cost > 0) {
                throw ValidationException::withMessages(['cancelReason' => 'Import charges are spread into this stock. Cancel them on its shipment first.']);
            }

            // A used phone's batch goes with its buyback record.
            if (! $fromBuyback && Buybacks::forStockIn($entry->id)) {
                throw ValidationException::withMessages(['quantity' => 'This stock is a used phone bought from a customer. Cancel it from Used Phone Buyback instead.']);
            }

            // A PO's received quantity comes from its GRN, so the two have to go together.
            if ($entry->grn_line_id !== null && ! $fromGrn) {
                throw ValidationException::withMessages(['quantity' => 'This stock came from a goods receipt. Cancel the receipt instead.']);
            }

            $snapshot = [
                'product_id' => $entry->product_id,
                'product_name' => $entry->product_name,
                'vendor_id' => $entry->vendor_id,
                'quantity' => $entry->quantity,
                'quantity_remaining' => $entry->quantity_remaining,
                'unit' => $entry->unit->value,
                'cost_price' => $entry->cost_price !== null ? (float) $entry->cost_price : null,
                'selling_price' => $entry->selling_price !== null ? (float) $entry->selling_price : null,
                'total_cost' => $entry->total_cost !== null ? (float) $entry->total_cost : null,
                'stock_date' => $entry->stock_date->toDateString(),
                'expiry_date' => $entry->expiry_date?->toDateString(),
                'note' => $entry->note,
            ];

            if (Quantity::compare($entry->quantity_remaining, $entry->quantity) < 0) {
                $consumed = Quantity::plain(Quantity::subtract($entry->quantity, $entry->quantity_remaining));
                $added = $entry->unit->allowsDecimals() ? $entry->unit->amount($entry->quantity) : Quantity::plain($entry->quantity).' units';

                throw ValidationException::withMessages([
                    'quantity' => "Cannot cancel: {$consumed} of the {$added} added by this entry have already been {$entry->consumedLabel()}. Adjust stock manually first.",
                ]);
            }

            $reversed = false;

            if ($entry->product_id !== null) {
                $product = Product::whereKey($entry->product_id)->lockForUpdate()->first();

                if ($product !== null) {
                    StockMovements::move($product, Quantity::subtract(0, $entry->quantity), StockMovementKind::StockInCancelled, $entry, BatchExpiry::today(), $userId, [
                        ['quantity' => Quantity::subtract(0, $entry->quantity), 'stock_in_id' => $entry->id, 'cost_price' => $entry->cost_price],
                    ], $reason !== '' ? $reason : null);
                    $reversed = true;
                }
            }

            $entry->update([
                'quantity_remaining' => 0,
                'status' => RecordStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => $reason !== '' ? $reason : null,
            ]);

            ModuleRevision::create([
                'shop_id' => $entry->shop_id,
                'revisionable_type' => StockIn::class,
                'revisionable_id' => $entry->id,
                'action' => RevisionAction::Cancelled,
                'user_id' => $userId,
                'reason' => $reason !== '' ? $reason : null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            return ['entry' => $entry, 'reversed' => $reversed];
        });
    }
}
