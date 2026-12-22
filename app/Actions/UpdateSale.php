<?php

namespace App\Actions;

use App\Enums\PriceTier;
use App\Enums\QuantityUnit;
use App\Enums\SaleRevisionAction;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Enums\StockMovementKind;
use App\Models\SaleRevision;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\Support\BatchExpiry;
use App\Support\BranchStock;
use App\Support\Quantity;
use App\Support\SaleCartMath;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateSale
{
    /**
     * @param  array<int, array{product_id: ?int, product_name: string, product_type: string, quantity: int|float|string, unit?: string, discount: float, custom_price: ?float}>  $lines
     */
    public static function handle(Sale $sale, array $lines, float $invoiceDiscount, ?int $customerId, ?int $userId, string $saleDate): Sale
    {
        return DB::transaction(function () use ($sale, $lines, $invoiceDiscount, $customerId, $userId, $saleDate) {
            $sale = Sale::withoutGlobalScope(ExcludesCancelledSalesScope::class)->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isCancelled()) {
                throw new \RuntimeException('A cancelled sale cannot be edited.');
            }

            // A food bill's charges and recipe stock come from its order: billed again from there, not edited.
            if ($sale->food_order_id !== null || $sale->source === \App\Enums\SaleSource::FoodOrder) {
                throw ValidationException::withMessages(['lines' => 'This is a food bill, so it can\'t be edited here. Cancel it and bill the order again instead.']);
            }

            // A sales tax invoice may already be in the buyer's records: it is cancelled and issued again, never changed.
            if ((float) $sale->tax_amount > 0) {
                throw ValidationException::withMessages(['lines' => 'This bill carries sales tax, so it can\'t be edited. Cancel it and issue it again instead.']);
            }

            // Company group P2: a foreign bill's rupees are tied to its foreign total and rate.
            if ($sale->currency !== null) {
                throw ValidationException::withMessages(['lines' => 'This bill is in '.$sale->currency->value.', so it cannot be edited. Cancel it and bill it again instead.']);
            }

            // Services carry who did them, memberships and package sessions; an edit rebuilds every line.
            if (ServiceLines::on($sale)) {
                throw ValidationException::withMessages(['lines' => 'This bill has services or memberships on it, so it can\'t be edited. Cancel it and ring it up again instead.']);
            }

            // Free scheme goods were claimed per sale at their cost; an edit would leave the claim wrong.
            if (\App\Models\SchemeRedemption::where('sale_id', $sale->id)->exists()) {
                throw ValidationException::withMessages(['lines' => 'This sale gave free goods under a scheme, so it can\'t be edited. Cancel it and make it again instead.']);
            }

            // Its returns point at these exact lines, which an edit rebuilds.
            SaleReturns::assertNoReturns($sale, 'total', 'edited');

            $sale->loadMissing(['items', 'payments']);

            $alreadyPaid = (float) $sale->payments()->sum('amount');

            $snapshot = [
                'subtotal' => (float) $sale->subtotal,
                'discount_amount' => (float) $sale->discount_amount,
                'total' => (float) $sale->total,
                'customer_id' => $sale->customer_id,
                'created_at' => $sale->created_at->toIso8601String(),
                'items' => $sale->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'stock_in_id' => $item->stock_in_id,
                    'product_name' => $item->product_name,
                    'product_type' => $item->product_type,
                    'unit_price' => (float) $item->unit_price,
                    'list_price' => $item->list_price !== null ? (float) $item->list_price : null,
                    'cost_price' => $item->cost_price !== null ? (float) $item->cost_price : null,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit->value,
                    'discount_amount' => (float) $item->discount_amount,
                    'promotion_discount' => (float) $item->promotion_discount,
                    'line_total' => (float) $item->line_total,
                ])->all(),
            ];

            // Warranty and serial stay as sold, per product, through any edit.
            $previousByProduct = $sale->items->whereNotNull('product_id')->keyBy('product_id');
            $previousOrphans = $sale->items->whereNull('product_id')->keyBy('product_name');

            $alreadyHeld = $sale->items->whereNotNull('stock_in_id')->groupBy('stock_in_id')
                ->map(fn ($items) => Quantity::sum($items->pluck('quantity')))->all();

            RestoreStockFifo::handle($sale->items, StockMovementKind::SaleEdit, $sale, $sale->created_at->toDateString(), $userId);

            $subtotal = 0.0;
            $newItemsData = [];
            $pendingStock = [];
            // Round B: the edit sells again from the sale's own branch (its stock is back there now).
            $pool = BranchStock::pool((int) $sale->shop_id, $sale->branch_id !== null ? (int) $sale->branch_id : null);

            foreach ($lines as $line) {
                if ($line['product_id'] === null) {
                    // A line whose product is gone keeps the unit it was sold in.
                    $unit = QuantityUnit::fromValue($line['unit'] ?? QuantityUnit::Piece);
                    $unit->assertQuantity($line['quantity'], 'lines', $line['product_name']);
                    $unitPrice = (float) $line['custom_price'];
                    $discount = (float) $line['discount'];
                    $lineTotal = SaleCartMath::lineTotal(['unit_price' => $unitPrice, 'quantity' => $line['quantity'], 'discount' => $discount]);
                    $subtotal += $lineTotal;

                    $newItemsData[] = [
                        'product_id' => null,
                        'stock_in_id' => null,
                        'product_name' => $line['product_name'],
                        'product_type' => $line['product_type'],
                        'unit_price' => $unitPrice,
                        'list_price' => $unitPrice,
                        'cost_price' => null,
                        'quantity' => Quantity::normalize($line['quantity']),
                        'unit' => $unit,
                        'discount_amount' => $discount,
                        'line_total' => $lineTotal,
                    ] + (($kept = $previousOrphans->get($line['product_name'])) ? ['serial_number' => $kept->serial_number, 'warranty_months' => $kept->warranty_months, 'warranty_type' => $kept->warranty_type] : [])
                      // Its promotion stays recorded, as far as the discount still covers it.
                      + ($kept?->promotion_id !== null ? ['promotion_id' => $kept->promotion_id, 'promotion_name' => $kept->promotion_name, 'promotion_discount' => min((float) $kept->promotion_discount, $discount)] : []);

                    continue;
                }

                $product = Product::whereKey($line['product_id'])->lockForUpdate()->first();

                if ($product === null) {
                    throw ValidationException::withMessages([
                        'lines' => "A product on this sale no longer exists and cannot have its quantity set.",
                    ]);
                }

                $product->unit->assertQuantity($line['quantity'], 'lines', $product->name);
                $quantity = Quantity::normalize($line['quantity']);

                BranchStock::assertCovers($product, $quantity, $pool, 'lines');

                $allocations = ConsumeStockFifo::handle($product, $quantity, $pool);
                BatchExpiry::assertNotDrawingExpired($product, $allocations, 'lines', $alreadyHeld);
                $overridePrice = $line['custom_price'] !== null ? (float) $line['custom_price'] : null;
                // A line sold at a trade price keeps it (PriceTiers): the price, unless one was typed, and the list price.
                $tierPrice = isset($line['tier_price']) ? (float) $line['tier_price'] : null;
                $overridePrice ??= $tierPrice;
                $previous = $previousByProduct->get($product->id);
                // An edit keeps the promotion the line was sold with, worked out again on the
                // new quantity and price, and never adds one. 'discount' is the line's own.
                $keptPromotion = $previous?->promotion_id !== null ? Promotion::withoutGlobalScopes()->find($previous->promotion_id) : null;
                $subLines = Promotions::priceLine($product, $overridePrice, (float) $line['discount'], $allocations, null, $keptPromotion);
                // Still whole packs after the edit: it keeps the pack it was sold in.
                $pack = SaleItem::packAttributes($line['pack_name'] ?? $previous?->pack_name, $line['pack_size'] ?? $previous?->pack_size, $quantity);
                $firstItem = count($newItemsData);

                foreach ($subLines as $subLine) {
                    $subtotal += $subLine['line_total'];
                    $newItemsData[] = $pack + [
                        'product_id' => $product->id,
                        'stock_in_id' => $subLine['stock_in_id'],
                        'product_name' => $line['product_name'],
                        'product_type' => $line['product_type'],
                        'unit_price' => $subLine['unit_price'],
                        'list_price' => $tierPrice ?? $subLine['list_price'],
                        'price_tier' => $tierPrice !== null ? ($line['price_tier'] ?? PriceTier::Trade->value) : null,
                        'cost_price' => $subLine['cost_price'],
                        'quantity' => $subLine['quantity'],
                        'unit' => $product->unit,
                        'discount_amount' => $subLine['discount_amount'],
                        'promotion_id' => $subLine['promotion_id'],
                        'promotion_name' => $subLine['promotion_name'],
                        'promotion_discount' => $subLine['promotion_discount'],
                        'line_total' => $subLine['line_total'],
                    ] + SaleItem::warrantyAttributesFor($product, $previousByProduct->get($product->id));
                }

                $pendingStock[] = [StockMovements::change($product, Quantity::subtract(0, $quantity)), $firstItem, count($newItemsData)];
            }

            // Whole paisas, so "less than already paid" can't trip on float noise.
            $subtotal = round($subtotal, 2);
            $clampedDiscount = min($invoiceDiscount, $subtotal);
            // A delivery charge (O2) stays as it was: editing the goods doesn't change the parcel.
            $newTotal = round(max(0.0, $subtotal - $clampedDiscount) + (float) $sale->delivery_charge, 2);

            if ($newTotal < $alreadyPaid) {
                throw ValidationException::withMessages([
                    'total' => "New total (Rs ".number_format($newTotal, 2).") is less than Rs ".number_format($alreadyPaid, 2)." already paid against this sale.",
                ]);
            }

            $amountDueAfter = max(0.0, $newTotal - $alreadyPaid);

            if ($customerId === null && $amountDueAfter > 0) {
                throw ValidationException::withMessages([
                    'customerId' => 'A customer is required while this sale still has a due balance.',
                ]);
            }

            $sale->items()->delete();

            $createdItems = [];

            foreach ($newItemsData as $itemData) {
                $createdItems[] = $sale->items()->create($itemData);
            }

            foreach ($pendingStock as [$pending, $from, $to]) {
                $pending->log(StockMovementKind::SaleEdit, $sale, Carbon::parse($saleDate)->toDateString(), $userId, array_map(
                    fn (SaleItem $item) => ['quantity' => Quantity::subtract(0, $item->quantity), 'stock_in_id' => $item->stock_in_id, 'cost_price' => $item->cost_price, 'line_id' => $item->id],
                    array_slice($createdItems, $from, $to - $from),
                ));
            }

            $sale->fill([
                'customer_id' => $customerId,
                'subtotal' => $subtotal,
                'discount_amount' => $clampedDiscount,
                'total' => $newTotal,
            ]);
            $sale->created_at = Carbon::parse($saleDate)->setTimeFrom($sale->created_at);
            $sale->save();

            SaleRevision::create([
                'sale_id' => $sale->id,
                'action' => SaleRevisionAction::Edited,
                'user_id' => $userId,
                'reason' => null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            // The register follows the new quantities and keeps the sale's details.
            Prescriptions::syncForSale($sale, null, $userId);
            LoyaltyPoints::syncForSale($sale, $userId);

            return $sale->fresh(['items', 'payments']);
        });
    }
}
