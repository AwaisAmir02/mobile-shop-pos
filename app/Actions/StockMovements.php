<?php

namespace App\Actions;

use App\Enums\StockMovementKind;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\PendingStockMovement;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;

/**
 * The one way products.stock_quantity changes, and the one writer of
 * stock_movements. StockMovementsTest fails if increment('stock_quantity')
 * or decrement('stock_quantity') appears anywhere else.
 *
 * A change is applied exactly as before, one increment or decrement on the
 * locked product row, so nothing that watches the product (low-stock alerts,
 * the ledger's ProductStockBuilder) sees anything new. Its rows are written
 * one per batch slice, in the same transaction:
 *
 * - move() when the document already exists (a cancel, a return, a write-off);
 * - change() then ->log() when the stock has to move before the document is
 *   saved (a sale checks the next line against stock the last one took).
 *
 * The caller holds the product's row lock, as every site already did.
 */
final class StockMovements
{
    /**
     * Applies a signed change now and returns what log() needs to write its rows.
     */
    public static function change(Product $product, int|float|string $delta): PendingStockMovement
    {
        $before = Quantity::normalize($product->stock_quantity ?? 0);
        $delta = Quantity::normalize($delta);
        $size = Quantity::fromThousandths(abs(Quantity::toThousandths($delta)));

        match (Quantity::compare($delta, 0)) {
            1 => $product->increment('stock_quantity', $size),
            -1 => $product->decrement('stock_quantity', $size),
            default => null,
        };

        return new PendingStockMovement($product, $before, $delta);
    }

    /**
     * Applies a signed change and writes its rows at once.
     *
     * @param  list<array{quantity: int|float|string, stock_in_id?: ?int, cost_price?: float|string|null, line_id?: ?int, moved_on?: string}>  $slices  signed, adding up to $delta; none means one row for all of it. A slice may carry its own date (an edit's reversal goes on the old one).
     */
    public static function move(Product $product, int|float|string $delta, StockMovementKind $kind, Model $source, string $movedOn, ?int $userId, array $slices = [], ?string $note = null): void
    {
        self::change($product, $delta)->log($kind, $source, $movedOn, $userId, $slices, $note);
    }

    /**
     * A new product's opening stock (the product form, quick-create, an import):
     * the stock is already on the row it was created with, so only its row is
     * written. Called from Product's created event.
     */
    public static function opening(Product $product): void
    {
        $quantity = Quantity::normalize($product->stock_quantity ?? 0);

        if (Quantity::compare($quantity, 0) === 0) {
            return;
        }

        (new PendingStockMovement($product, 0, $quantity))->log(
            StockMovementKind::Opening, $product, BatchExpiry::today(), auth()->id(),
            [['quantity' => $quantity, 'cost_price' => $product->cost_price]], 'Opening stock when the product was added',
        );
    }

    /**
     * Writes the rows, with each one's balance after it, in order.
     *
     * @internal through PendingStockMovement::log()
     */
    public static function write(Product $product, int|float $before, int|float $delta, StockMovementKind $kind, Model $source, string $movedOn, ?int $userId, array $slices, ?string $note): void
    {
        $slices = $slices === [] ? [['quantity' => $delta]] : $slices;
        $total = array_sum(array_map(fn (array $slice) => Quantity::toThousandths($slice['quantity']), $slices));

        if ($total !== Quantity::toThousandths($delta)) {
            throw new \LogicException("Stock movement slices for product {$product->id} add up to ".Quantity::fromThousandths($total)." but the stock changed by {$delta}.");
        }

        $balance = Quantity::toThousandths($before);
        $branchId = $source->getAttribute('branch_id') ?? BranchContext::current()->recordingBranchIdFor((int) $product->shop_id);
        $now = now();
        $rows = [];

        foreach ($slices as $slice) {
            $quantity = Quantity::toThousandths($slice['quantity']);

            if ($quantity === 0) {
                continue;
            }

            $balance += $quantity;
            $rows[] = [
                'shop_id' => $product->shop_id,
                'branch_id' => $branchId,
                'product_id' => $product->id,
                'stock_in_id' => $slice['stock_in_id'] ?? null,
                'quantity' => number_format($quantity / 1000, 3, '.', ''),
                'balance_after' => number_format($balance / 1000, 3, '.', ''),
                'cost_price' => isset($slice['cost_price']) ? round((float) $slice['cost_price'], 2) : null,
                'kind' => $kind->value,
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'source_line_id' => $slice['line_id'] ?? null,
                'note' => $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
                'user_id' => $userId,
                'moved_on' => $slice['moved_on'] ?? $movedOn,
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            StockMovement::withoutGlobalScopes()->insert($rows);
        }
    }
}
