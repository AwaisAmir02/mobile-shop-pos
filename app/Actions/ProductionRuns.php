<?php

namespace App\Actions;

use App\Enums\PaymentStatus;
use App\Enums\RecordStatus;
use App\Models\FoodIngredientUse;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\StockIn;
use App\Enums\StockMovementKind;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bakery production (Food group P1): "made 40 cakes today". The product's
 * recipe (Recipes, for one unit) is taken from stock for the quantity made,
 * on the Recipes rule: what stock holds is taken, the rest is a shortfall
 * on the food-cost report, never a refusal. The finished goods come in as a
 * batch of their own (a StockIn row with production_run_id and no vendor),
 * at what the ingredients taken cost, with the expiry date given, so the
 * register sells them soonest-expiry first like any batch.
 *
 * Money: nothing is bought, so there is no payable (the batch is "paid" in
 * full) and StockInBuilder posts nothing for it. The ingredients' value moves
 * into the finished batch; only the paisa a per-unit cost rounds off is
 * posted, by ProductionRunBuilder, so Inventory keeps matching the batches.
 */
class ProductionRuns
{
    public static function record(int $shopId, int $productId, int|float|string $quantity, string $madeOn, ?string $expiryDate, ?string $note, ?int $userId): ProductionRun
    {
        $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find($productId)
            ?? throw ValidationException::withMessages(['productId' => 'Choose what was made.']);

        $product->unit->assertQuantity($quantity, 'quantity', $product->name);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $madeOn) || $madeOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['madeOn' => 'Enter the day it was made, today or earlier.']);
        }

        if (filled($expiryDate) && $expiryDate < $madeOn) {
            throw ValidationException::withMessages(['expiryDate' => 'It can\'t expire before it was made.']);
        }

        $needs = Recipes::needsForProduct($product, $quantity);

        if ($needs === []) {
            throw ValidationException::withMessages(['productId' => $product->name.' has no recipe yet. Add what one takes first.']);
        }

        return DB::transaction(function () use ($shopId, $product, $quantity, $madeOn, $expiryDate, $note, $userId, $needs) {
            $run = ProductionRun::create([
                'shop_id' => $shopId,
                'product_id' => $product->id,
                'quantity' => Quantity::normalize($quantity),
                'made_on' => $madeOn,
                'expiry_date' => filled($expiryDate) ? $expiryDate : null,
                'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null,
                'user_id' => $userId,
                'status' => RecordStatus::Active,
            ]);

            $cost = 0.0;

            foreach ($needs as $ingredientId => $needed) {
                $cost += Recipes::take((int) $ingredientId, $needed, $shopId, $madeOn, ['production_run_id' => $run->id]);
            }

            $cost = round($cost, 2);
            $shortfall = round(FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->where('shortfall', true)->get()->sum(fn (FoodIngredientUse $use) => $use->value()), 2);
            $unitCost = round($cost / (float) $quantity, 2);
            $batchValue = Quantity::money($unitCost, $quantity);

            $product = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $pending = StockMovements::change($product, Quantity::normalize($quantity));

            $batch = StockIn::create([
                'shop_id' => $shopId,
                'product_id' => $product->id,
                'vendor_id' => null,
                'production_run_id' => $run->id,
                'product_name' => $product->name,
                'user_id' => $userId,
                'quantity' => Quantity::normalize($quantity),
                'unit' => $product->unit,
                'cost_price' => $unitCost,
                'selling_price' => $product->price,
                'quantity_remaining' => Quantity::normalize($quantity),
                'total_cost' => $batchValue,
                'payment_status' => PaymentStatus::Paid,
                'amount_paid' => $batchValue,
                'stock_date' => $madeOn,
                'expiry_date' => filled($expiryDate) ? $expiryDate : null,
                'note' => 'Made in-house (production #'.$run->id.')',
            ]);

            $pending->log(StockMovementKind::Production, $run, $madeOn, $userId, [
                ['quantity' => $batch->quantity, 'stock_in_id' => $batch->id, 'cost_price' => $batch->cost_price],
            ]);

            $run->update(['total_cost' => $cost, 'shortfall_cost' => $shortfall]);

            return $run;
        });
    }

    /**
     * A run recorded by mistake: only while none of what it made has been sold
     * or written off. The ingredients go back where they came from.
     */
    public static function cancel(ProductionRun $run, ?string $reason, ?int $userId): void
    {
        DB::transaction(function () use ($run, $reason, $userId) {
            $run = ProductionRun::withoutGlobalScopes()->whereKey($run->id)->lockForUpdate()->firstOrFail();

            if ($run->isCancelled()) {
                return;
            }

            $batch = StockIn::withoutGlobalScopes()->where('production_run_id', $run->id)->lockForUpdate()->first();

            if ($batch !== null && Quantity::compare($batch->quantity_remaining, $batch->quantity) !== 0) {
                throw ValidationException::withMessages(['production' => 'Some of what this run made has been sold or written off, so it can\'t be undone. Write off what is left instead.']);
            }

            if ($batch !== null) {
                $batch->update(['status' => RecordStatus::Cancelled, 'quantity_remaining' => 0, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => 'Production cancelled']);
                $made = Product::withoutGlobalScopes()->whereKey($run->product_id)->lockForUpdate()->first();

                if ($made !== null) {
                    $out = Quantity::subtract(0, $run->quantity);
                    StockMovements::move($made, $out, StockMovementKind::ProductionCancelled, $run, BatchExpiry::today(), $userId, [
                        ['quantity' => $out, 'stock_in_id' => $batch->id, 'cost_price' => $batch->cost_price],
                    ], filled($reason) ? mb_substr(trim($reason), 0, 255) : null);
                }
            }

            Recipes::giveBack(FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->where('shortfall', false)->get());
            FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->delete();

            $run->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);
        });
    }
}
