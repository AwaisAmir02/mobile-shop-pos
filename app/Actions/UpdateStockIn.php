<?php

namespace App\Actions;

use App\Enums\RevisionAction;
use App\Enums\StockMovementKind;
use App\Models\ModuleRevision;
use App\Models\Product;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Models\StockIn;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateStockIn
{
    /**
     * @param  array{quantity: int|float|string, vendor_id: ?int, stock_date: string, note: ?string, cost_price: ?float, selling_price: ?float, expiry_date?: ?string, batch_number?: ?string}  $fields
     */
    public static function handle(StockIn $entry, array $fields, ?int $userId): StockIn
    {
        return DB::transaction(function () use ($entry, $fields, $userId) {
            $entry = StockIn::withoutGlobalScope(ExcludesCancelledScope::class)->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->isCancelled()) {
                throw new \RuntimeException('A cancelled stock-in entry cannot be edited.');
            }

            if ($entry->production_run_id !== null) {
                throw ValidationException::withMessages(['quantity' => 'This stock was made in-house, so it can\'t be edited here. Undo it from Production and record it again.']);
            }

            if ($entry->isOpening()) {
                throw ValidationException::withMessages(['quantity' => 'This is the opening stock the product was added with, not a stock-in. Use Adjust stock on the product to change it.']);
            }

            if ($entry->isTransferred()) {
                throw ValidationException::withMessages(['quantity' => 'This stock came from another branch on a transfer, not a stock-in, so it can be changed only by sending it back on a new transfer.']);
            }

            if ($entry->origin === \App\Enums\StockInOrigin::Returned) {
                throw ValidationException::withMessages(['quantity' => 'This stock came back on a return at this branch, not a stock-in. Cancel the return instead.']);
            }

            if (Buybacks::forStockIn($entry->id)) {
                throw ValidationException::withMessages(['quantity' => 'This stock is a used phone bought from a customer, so it can\'t be edited here. Cancel the buyback and record it again.']);
            }

            $snapshot = [
                'quantity' => $entry->quantity,
                'quantity_remaining' => $entry->quantity_remaining,
                'unit' => $entry->unit->value,
                'vendor_id' => $entry->vendor_id,
                'cost_price' => $entry->cost_price !== null ? (float) $entry->cost_price : null,
                'selling_price' => $entry->selling_price !== null ? (float) $entry->selling_price : null,
                'total_cost' => $entry->total_cost !== null ? (float) $entry->total_cost : null,
                'stock_date' => $entry->stock_date->toDateString(),
                'expiry_date' => $entry->expiry_date?->toDateString(),
                'batch_number' => $entry->batch_number,
                'note' => $entry->note,
            ];

            $entry->unit->assertQuantity($fields['quantity'], 'quantity', $entry->product_name);
            $newQuantity = Quantity::normalize($fields['quantity']);

            // Whole thousandths, so "no change" really is exactly zero.
            $delta = Quantity::toThousandths($newQuantity) - Quantity::toThousandths($entry->quantity);

            // A PO's received quantity comes from its GRN, so the two can't disagree.
            if ($delta !== 0 && $entry->grn_line_id !== null) {
                throw ValidationException::withMessages(['quantity' => 'This stock came from a goods receipt, so its quantity can\'t be changed here. Cancel the receipt and record it again.']);
            }

            // Its dues stay with the vendor on its Purchase Order.
            if ($entry->grn_line_id !== null && (int) ($fields['vendor_id'] ?? 0) !== (int) $entry->vendor_id) {
                throw ValidationException::withMessages(['editVendorId' => 'This stock came from a goods receipt, so its vendor can\'t be changed here. Cancel the receipt and record it again.']);
            }

            // An approved invoice set this cost, and its total may not be cost × quantity.
            $costHeldByInvoice = $entry->grn_line_id !== null && VendorInvoices::holdsCost($entry);

            if ($costHeldByInvoice && ($fields['cost_price'] === null || round((float) $fields['cost_price'], 2) !== round((float) $entry->cost_price, 2))) {
                throw ValidationException::withMessages(['editCostPrice' => 'An approved vendor invoice set this cost. Cancel the invoice to change it.']);
            }

            // Company group P2: import charges are in this cost, or it was bought in a foreign currency.
            if (($entry->currency !== null || (float) $entry->landed_cost > 0) && ($fields['cost_price'] === null || round((float) $fields['cost_price'], 2) !== round((float) $entry->cost_price, 2))) {
                throw ValidationException::withMessages(['editCostPrice' => 'This stock was imported, so its cost comes from its order and shipment charges. Cancel those to change it.']);
            }

            // Round B: part of it went to another branch as a split batch with this cost and these dates, so they stay as they are.
            if ($split = $entry->splitReason()) {
                $costChanged = ($fields['cost_price'] === null ? null : round((float) $fields['cost_price'], 2)) !== ($entry->cost_price === null ? null : round((float) $entry->cost_price, 2));
                $dateChanged = \Carbon\Carbon::parse($fields['stock_date'])->toDateString() !== $snapshot['stock_date'];
                $expiryChanged = array_key_exists('expiry_date', $fields) && ($fields['expiry_date'] ? \Carbon\Carbon::parse($fields['expiry_date'])->toDateString() : null) !== $snapshot['expiry_date'];

                if ($costChanged || $dateChanged || $expiryChanged) {
                    throw ValidationException::withMessages(['editCostPrice' => "Some of this stock {$split} with this cost, stock date and expiry, so those can't change now."]);
                }
            }

            $newQuantityRemaining = $entry->quantity_remaining;
            $newStockDate = \Carbon\Carbon::parse($fields['stock_date'])->toDateString();
            $dateChanged = $newStockDate !== $snapshot['stock_date'];
            $pending = null;

            if ($entry->product_id === null) {
                $newQuantityRemaining = $newQuantity;
            } elseif ($delta !== 0 || $dateChanged) {
                $product = Product::whereKey($entry->product_id)->lockForUpdate()->first();

                if ($product === null && $delta === 0) {
                    // Only the date moved, and there is no product left to log it on.
                } elseif ($product === null) {
                    throw ValidationException::withMessages([
                        'quantity' => 'The product on this stock-in entry no longer exists, so its quantity cannot be changed.',
                    ]);
                }

                $change = Quantity::fromThousandths(abs($delta));

                if ($product === null) {
                    // See above: nothing to change.
                } elseif ($delta === 0) {
                    $pending = StockMovements::change($product, 0);
                } elseif ($delta > 0) {
                    $pending = StockMovements::change($product, $change);
                    $newQuantityRemaining = Quantity::add($newQuantityRemaining, $change);
                } else {
                    if (Quantity::compare($entry->quantity_remaining, $change) < 0) {
                        $consumed = Quantity::plain(Quantity::subtract($entry->quantity, $entry->quantity_remaining));
                        $consumedLabel = $entry->unit->allowsDecimals() ? $entry->unit->amount($consumed) : "{$consumed} units";
                        $left = $entry->unit->amount($entry->quantity_remaining);

                        throw ValidationException::withMessages([
                            'quantity' => "Cannot reduce quantity: {$consumedLabel} from this entry have already been {$entry->consumedLabel()}, leaving only {$left} available to remove. Adjust stock manually first.",
                        ]);
                    }

                    $pending = StockMovements::change($product, Quantity::subtract(0, $change));
                    $newQuantityRemaining = Quantity::subtract($newQuantityRemaining, $change);
                }
            }

            $newTotalCost = $costHeldByInvoice
                ? ($entry->total_cost !== null ? (float) $entry->total_cost : null)
                : ($fields['cost_price'] !== null ? Quantity::money($fields['cost_price'], $newQuantity) : null);
            $newTotalCostFloat = $newTotalCost ?? 0.0;

            if ($newTotalCostFloat < (float) $entry->amount_paid) {
                throw ValidationException::withMessages([
                    'quantity' => 'New total cost (Rs '.number_format($newTotalCostFloat, 2).') is less than Rs '.number_format((float) $entry->amount_paid, 2).' already paid against this stock-in entry.',
                ]);
            }

            $entry->update([
                'quantity' => $newQuantity,
                'quantity_remaining' => $newQuantityRemaining,
                'vendor_id' => $fields['vendor_id'],
                'cost_price' => $fields['cost_price'],
                'selling_price' => $fields['selling_price'],
                'total_cost' => $newTotalCost,
                'stock_date' => $fields['stock_date'],
                ...(array_key_exists('expiry_date', $fields) ? ['expiry_date' => $fields['expiry_date']] : []),
                ...(array_key_exists('batch_number', $fields) ? ['batch_number' => CreateStockIn::batchNumber($fields['batch_number'])] : []),
                'note' => $fields['note'],
            ]);

            // The batch as it was comes off on its old date and goes back as it is now on its new one.
            $pending?->log(StockMovementKind::StockInEdit, $entry, $newStockDate, $userId, [
                ['quantity' => Quantity::subtract(0, $snapshot['quantity']), 'stock_in_id' => $entry->id, 'cost_price' => $snapshot['cost_price'], 'moved_on' => $snapshot['stock_date']],
                ['quantity' => $newQuantity, 'stock_in_id' => $entry->id, 'cost_price' => $entry->cost_price],
            ]);

            ModuleRevision::create([
                'shop_id' => $entry->shop_id,
                'revisionable_type' => StockIn::class,
                'revisionable_id' => $entry->id,
                'action' => RevisionAction::Edited,
                'user_id' => $userId,
                'reason' => null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            return $entry;
        });
    }
}
