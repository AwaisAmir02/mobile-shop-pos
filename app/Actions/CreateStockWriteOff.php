<?php

namespace App\Actions;

use App\Enums\StockMovementKind;
use App\Enums\WriteOffReason;
use App\Models\Product;
use App\Models\StockIn;
use App\Models\StockWriteOff;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes stock out exactly the way a sale does, through the same batch path,
 * but with no revenue and no customer. Given a batch, it draws from that one;
 * otherwise from whichever batch would sell next. Purchase records and vendor
 * balances aren't touched: the stock was still bought and still owed for.
 */
class CreateStockWriteOff
{
    public static function handle(Product $product, mixed $quantity, WriteOffReason $reason, ?string $note, ?int $userId, string $date, ?int $stockInId = null, StockMovementKind $kind = StockMovementKind::WriteOff): StockWriteOff
    {
        if ($reason === WriteOffReason::Other && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what happened when the reason is Other.']);
        }

        return DB::transaction(function () use ($product, $quantity, $reason, $note, $userId, $date, $stockInId, $kind) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            $product->unit->assertQuantity($quantity, 'quantity', $product->name);
            $quantity = Quantity::normalize($quantity);

            // Round B: stock is written off at the branch it is recorded at, out of that branch's batches.
            $pool = BranchStock::sellingPool((int) $product->shop_id);

            if ($pool === null && Quantity::compare($product->stock_quantity, $quantity) < 0) {
                throw ValidationException::withMessages(['quantity' => 'Only '.$product->stockLabel()." of {$product->name} in stock."]);
            }

            if ($pool !== null && $stockInId === null) {
                BranchStock::assertCovers($product, $quantity, $pool, 'quantity');
            }

            $allocations = $stockInId !== null
                ? ConsumeStockFifo::handleFromBatch($product, self::batchOf($product, $stockInId), $quantity, $pool)
                : ConsumeStockFifo::handle($product, $quantity, $pool);

            $pending = StockMovements::change($product, Quantity::subtract(0, $quantity));

            $hasCost = collect($allocations)->contains(fn (array $allocation) => $allocation['cost_price'] !== null);

            $writeOff = StockWriteOff::create([
                'shop_id' => $product->shop_id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'user_id' => $userId,
                'quantity' => $quantity,
                'unit' => $product->unit,
                'reason' => $reason,
                'note' => filled($note) ? $note : null,
                'written_off_on' => $date,
                'total_cost' => $hasCost ? collect($allocations)->sum(fn (array $allocation) => Quantity::money($allocation['cost_price'] ?? 0, $allocation['quantity'])) : null,
            ]);

            $items = [];

            foreach ($allocations as $allocation) {
                $items[] = $writeOff->items()->create([
                    'shop_id' => $product->shop_id,
                    'product_id' => $product->id,
                    'stock_in_id' => $allocation['stock_in_id'],
                    'product_name' => $product->name,
                    'quantity' => $allocation['quantity'],
                    'cost_price' => $allocation['cost_price'],
                ]);
            }

            $pending->log($kind, $writeOff, $date, $userId, array_map(
                fn ($item) => ['quantity' => Quantity::subtract(0, $item->quantity), 'stock_in_id' => $item->stock_in_id, 'cost_price' => $item->cost_price, 'line_id' => $item->id],
                $items,
            ), $reason->label().(filled($note) ? ': '.$note : ''));

            return $writeOff;
        });
    }

    protected static function batchOf(Product $product, int $stockInId): StockIn
    {
        return StockIn::where('product_id', $product->id)->whereKey($stockInId)->first()
            ?? throw ValidationException::withMessages(['stockInId' => 'That batch isn\'t part of this product.']);
    }
}
