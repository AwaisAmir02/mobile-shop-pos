<?php

namespace App\Actions;

use App\Enums\PaymentStatus;
use App\Enums\StockInPaymentSource;
use App\Enums\StockMovementKind;
use App\Enums\WriteOffReason;
use App\Models\Product;
use App\Models\StockIn;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one way stock arrives: each line becomes one batch (a stock_ins row) and
 * adds to its product's stock. What's paid at the time is shared across the
 * lines by their cost. These rows are the single source of FIFO/FEFO order,
 * batch cost and what's owed to the vendor.
 *
 * An adjustment batch (StockAdjustments, stock found on a count) has no vendor
 * and nothing owed or paid: no payment row, so no money moves, and the ledger
 * posts it against Adjustments. Every line is a stock movement on its batch.
 */
class CreateStockIn
{
    /**
     * @param  array<int, array{product_id: int, quantity: int|float|string, cost_price: ?float, selling_price: float, expiry_date?: ?string, batch_number?: ?string, grn_line_id?: int}>  $lines
     * @return Collection<int, StockIn> one per line, in order
     */
    public static function handle(array $lines, ?int $vendorId, string $paymentStatus, ?float $amountPaid, string $stockDate, ?string $note, ?int $userId, ?int $branchId = null, ?string $paymentMethod = null, ?int $shopAccountId = null, ?WriteOffReason $adjustment = null): Collection
    {
        $lines = array_values($lines);
        $count = count($lines);

        $grandTotal = self::grandTotalCost($lines);

        $headerAmountPaid = match ($paymentStatus) {
            'paid' => $grandTotal,
            'partial' => $amountPaid ?? 0.0,
            default => 0.0,
        };

        return DB::transaction(function () use ($lines, $count, $grandTotal, $headerAmountPaid, $vendorId, $stockDate, $note, $userId, $branchId, $paymentMethod, $shopAccountId, $adjustment) {
            $amountAllocated = 0.0;
            $entries = collect();
            // One receipt for the lines saved together, numbered by the first line's id.
            $receiptId = null;

            foreach ($lines as $index => $line) {
                $product = Product::whereKey($line['product_id'])->lockForUpdate()->firstOrFail();
                // A screen's cart is client-held state, so the product's own unit decides here.
                $product->unit->assertQuantity($line['quantity'], 'quantity', $product->name);
                $pending = StockMovements::change($product, Quantity::normalize($line['quantity']));

                $lineTotalCost = self::lineTotalCost($line);

                $isLast = $index === $count - 1;
                $lineAmountPaid = $grandTotal > 0
                    ? ($isLast ? round($headerAmountPaid - $amountAllocated, 2) : round($headerAmountPaid * ($lineTotalCost / $grandTotal), 2))
                    : 0.0;
                $amountAllocated += $lineAmountPaid;

                $linePaymentStatus = match (true) {
                    $lineTotalCost > 0 && $lineAmountPaid >= $lineTotalCost => PaymentStatus::Paid,
                    $lineAmountPaid > 0 => PaymentStatus::Partial,
                    default => PaymentStatus::Unpaid,
                };

                $entry = StockIn::create([
                    'product_id' => $product->id,
                    'vendor_id' => $vendorId,
                    'product_name' => $product->name,
                    'user_id' => $userId,
                    'quantity' => Quantity::normalize($line['quantity']),
                    'unit' => $product->unit,
                    'pack_name' => ! empty($line['packs']) ? $line['pack_name'] : null,
                    'pack_size' => ! empty($line['packs']) ? (int) $line['pack_size'] : null,
                    'packs' => ! empty($line['packs']) ? (int) $line['packs'] : null,
                    'cost_price' => $line['cost_price'],
                    'selling_price' => $line['selling_price'],
                    'quantity_remaining' => Quantity::normalize($line['quantity']),
                    'total_cost' => $line['cost_price'] !== null ? $lineTotalCost : null,
                    'payment_status' => $linePaymentStatus,
                    'amount_paid' => $lineAmountPaid,
                    'stock_date' => $stockDate,
                    'expiry_date' => $product->sellsByExpiry() ? ($line['expiry_date'] ?? null) : null,
                    'batch_number' => self::batchNumber($line['batch_number'] ?? null),
                    // Bonus pieces that came free (already in quantity; the cost is spread over them).
                    'free_quantity' => ! empty($line['free_quantity']) ? Quantity::normalize($line['free_quantity']) : null,
                    'note' => $note !== null && $note !== '' ? $note : null,
                    'grn_line_id' => $line['grn_line_id'] ?? null,
                    'receipt_id' => $receiptId,
                    'adjustment_reason' => $adjustment?->value,
                    // Otherwise the branch the person is working in.
                    ...($branchId !== null ? ['branch_id' => $branchId] : []),
                ]);

                // The first line's own id names the receipt. Written straight to the
                // row, so no model event (ledger posting) sees it as an edit.
                if ($receiptId === null) {
                    $receiptId = $entry->id;
                    StockIn::withoutGlobalScopes()->whereKey($entry->id)->toBase()->update(['receipt_id' => $receiptId]);
                    $entry->receipt_id = $receiptId;
                    $entry->syncOriginalAttribute('receipt_id');
                }

                $pending->log(
                    $adjustment !== null ? StockMovementKind::Adjustment : StockMovementKind::StockIn, $entry, $stockDate, $userId,
                    [['quantity' => $entry->quantity, 'stock_in_id' => $entry->id, 'cost_price' => $entry->cost_price]],
                    $adjustment !== null ? $adjustment->label().($note !== null && $note !== '' ? ': '.$note : '') : null,
                );

                // Dated history of this line's share of the purchase-time payment. An adjustment batch paid nothing.
                if (round($lineAmountPaid, 2) != 0.0 && $adjustment === null) {
                    $entry->payments()->create([
                        'shop_id' => $entry->shop_id,
                        'user_id' => $userId,
                        'amount' => $lineAmountPaid,
                        'payment_date' => $stockDate,
                        'source' => StockInPaymentSource::Initial,
                        'payment_method' => $paymentMethod,
                        'shop_account_id' => $shopAccountId,
                    ]);
                }

                $entries->push($entry);
            }

            return $entries;
        });
    }

    /**
     * A line bought in packs carries its exact total (packs x pack cost), since
     * its per-piece cost is rounded; anything else is quantity x cost.
     *
     * @param array{quantity: mixed, cost_price: ?float, total_cost?: ?float} $line
     */
    public static function lineTotalCost(array $line): float
    {
        if ($line['cost_price'] === null) {
            return 0.0;
        }

        return isset($line['total_cost']) ? round((float) $line['total_cost'], 2) : Quantity::money($line['cost_price'], $line['quantity']);
    }

    /** The batch or lot number printed on the pack, tidied; blank is none. */
    public static function batchNumber(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, 50);
    }

    public static function grandTotalCost(array $lines): float
    {
        return round(array_sum(array_map(fn (array $line) => self::lineTotalCost($line), $lines)), 2);
    }
}
