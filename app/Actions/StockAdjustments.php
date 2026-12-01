<?php

namespace App\Actions;

use App\Enums\StockMovementKind;
use App\Enums\WriteOffReason;
use App\Models\Product;
use App\Models\StockIn;
use App\Models\StockWriteOff;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adjust stock: the product's count set right with a reason, replacing the old
 * free edit of stock_quantity on the Products form (stock-adjust permission).
 *
 * - Less than the shop holds: a write-off (CreateStockWriteOff) for the
 *   difference, from the batches that would sell next, posted as before.
 * - More: an adjustment batch (no vendor, nothing owed, nothing paid) at the
 *   cost given, by default the newest batch's (Recipes::lastCost), so FIFO and
 *   cost keep working. The ledger posts it Inventory against Adjustments.
 *
 * Either way the movement rows say Stock adjustment.
 */
final class StockAdjustments
{
    /**
     * @param  int|float|string  $change  signed: the new count less the stock now
     * @return StockIn|StockWriteOff|null the document it made, none when nothing changed
     */
    public static function adjust(Product $product, int|float|string $change, WriteOffReason $reason, ?string $note, ?float $cost, ?int $userId, ?string $date = null): StockIn|StockWriteOff|null
    {
        $date ??= BatchExpiry::today();
        $product->unit->assertQuantity(Quantity::fromThousandths(abs(Quantity::toThousandths($change))), 'change', $product->name);
        $change = Quantity::normalize($change);

        if (Quantity::compare($change, 0) === 0) {
            return null;
        }

        if ($date > BatchExpiry::today()) {
            throw ValidationException::withMessages(['date' => 'Stock can\'t be adjusted for a day that hasn\'t come yet.']);
        }

        if (Quantity::compare($change, 0) < 0) {
            return CreateStockWriteOff::handle($product, Quantity::fromThousandths(abs(Quantity::toThousandths($change))), $reason, $note, $userId, $date, kind: StockMovementKind::Adjustment);
        }

        if (! in_array($reason, WriteOffReason::forIncrease(), true)) {
            throw ValidationException::withMessages(['reason' => 'Stock found or miscounted goes up as a Count correction, or Other with a note.']);
        }

        if ($reason === WriteOffReason::Other && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what happened when the reason is Other.']);
        }

        if ($cost === null || $cost < 0) {
            throw ValidationException::withMessages(['cost' => 'Enter what each one cost, so the stock is valued right.']);
        }

        return DB::transaction(fn () => CreateStockIn::handle(
            [['product_id' => $product->id, 'quantity' => $change, 'cost_price' => round($cost, 2), 'selling_price' => (float) $product->price]],
            null, 'paid', null, $date, filled($note) ? $note : null, $userId, adjustment: $reason,
        )->sole());
    }

    /** What a found unit is valued at unless the user says otherwise: the newest batch's cost, else the product's. */
    public static function defaultCost(Product $product): ?float
    {
        return Recipes::lastCost($product);
    }
}
