<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\InspectionStatus;
use App\Enums\PaymentStatus;
use App\Enums\RecordStatus;
use App\Models\FoodIngredientUse;
use App\Models\Inspection;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\WorkOrder;
use App\Models\Shop;
use App\Models\StockIn;
use App\Enums\StockMovementKind;
use App\Support\BatchExpiry;
use App\Support\Byproducts;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Production: "made 40 cakes today" (Food group P1, bakeries) or "made 500
 * cartons" (Company group P1, manufacturers). The product's recipe, its bill
 * of materials for one unit (Recipes), is taken from stock for the quantity
 * started. The finished goods come in as a batch of their own (a StockIn row
 * with production_run_id and no vendor), with the expiry date given, so the
 * register sells them like any batch.
 *
 * Short materials follow the shop's kind of business (refusesShortage):
 * - a kitchen is never stopped: what stock holds is taken, the rest is a
 *   shortfall on the food-cost report (the Recipes rule);
 * - a factory counts its materials, so a run that needs more than stock
 *   holds is refused, naming what is short, and nothing is taken.
 *
 * Cost: what the materials taken cost, plus the product's conversion cost
 * (labour and overhead per unit, products.conversion_cost) for every unit
 * started. Rejects (rejected_quantity) don't come into stock: the good units
 * carry the whole cost, so a run's yield shows in its unit cost.
 *
 * Money: nothing is bought, so there is no payable (the batch is "paid" in
 * full) and StockInBuilder posts nothing for it. The materials' value moves
 * into the finished batch; ProductionRunBuilder posts the conversion cost
 * (Inventory against Production Overhead Absorbed) and the paisa a per-unit
 * cost rounds off, so Inventory keeps matching the batches.
 *
 * By-products (Support\Byproducts) come in as batches of their own on the
 * run, at the value given, and that value comes off what the main batch
 * carries, so the run's whole cost is still in stock once.
 */
class ProductionRuns
{
    /** Whether a run that needs more materials than stock holds is refused (a factory) rather than recorded with a shortfall (a kitchen). */
    public static function refusesShortage(Shop $shop): bool
    {
        return $shop->usesTool(CompanyTool::Manufacturing);
    }

    /**
     * @param  list<array{reason?: mixed, quantity?: mixed, note?: mixed}>  $rejects  why the rejects were rejected (Company group P2); when given they add up to $rejected
     * @param  list<array{product_id?: mixed, quantity?: mixed, value?: mixed}>  $byproducts  what else came out, valued per unit (Support\Byproducts)
     */
    public static function record(
        int $shopId, int $productId, int|float|string $quantity, string $madeOn, ?string $expiryDate, ?string $note, ?int $userId,
        int|float|string $rejected = 0, array $rejects = [], array $byproducts = [],
    ): ProductionRun {
        $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find($productId)
            ?? throw ValidationException::withMessages(['productId' => 'Choose what was made.']);

        [$rejected, $rejectRows] = self::checkMade($product, $quantity, $rejected, $rejects, $madeOn, $expiryDate);
        $byproducts = Byproducts::check($shopId, $product->id, $byproducts);

        $needs = Recipes::needsForProduct($product, $quantity);

        if ($needs === []) {
            throw ValidationException::withMessages(['productId' => $product->name.' has no recipe yet. Add what one takes first.']);
        }

        $refuse = self::refusesShortage(Shop::findOrFail($shopId));

        return DB::transaction(function () use ($shopId, $product, $quantity, $rejected, $rejectRows, $byproducts, $madeOn, $expiryDate, $note, $userId, $needs, $refuse) {
            if ($refuse) {
                // The run is recorded at the branch whoever records it works in, and draws on its stock.
                self::assertMaterialsInStock($shopId, $needs, pool: \App\Support\BranchStock::pool($shopId, \App\Support\BranchContext::current()->recordingBranchIdFor($shopId)));
            }

            $run = ProductionRun::create([
                'shop_id' => $shopId,
                'product_id' => $product->id,
                'quantity' => Quantity::normalize($quantity),
                'rejected_quantity' => Quantity::normalize($rejected),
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
            $conversion = Quantity::money((float) $product->conversion_cost, $quantity);
            $shortfall = round(FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->where('shortfall', true)->get()->sum(fn (FoodIngredientUse $use) => $use->value()), 2);

            self::finish($run, $product, $cost, $conversion, 0.0, null, $rejectRows, $userId, $byproducts);
            $run->update(['shortfall_cost' => $shortfall]);

            return $run;
        });
    }

    /**
     * The quantities and dates of a run, checked: [rejected, reject lines].
     *
     * @return array{0: int|float|string, 1: list<array{reason: string, quantity: int|float, note: ?string}>}
     */
    public static function checkMade(Product $product, int|float|string $quantity, int|float|string|null $rejected, array $rejects, string $madeOn, ?string $expiryDate): array
    {
        $product->unit->assertQuantity($quantity, 'quantity', $product->name);
        $rejected = blank($rejected) ? 0 : $rejected;

        if (Quantity::compare($rejected, 0) !== 0) {
            $product->unit->assertQuantity($rejected, 'rejectedQuantity', $product->name);
        }

        if (Quantity::compare($rejected, 0) < 0 || Quantity::compare($rejected, $quantity) >= 0) {
            throw ValidationException::withMessages(['rejectedQuantity' => 'Rejects have to be fewer than the quantity made.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $madeOn) || $madeOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['madeOn' => 'Enter the day it was made, today or earlier.']);
        }

        if (filled($expiryDate) && $expiryDate < $madeOn) {
            throw ValidationException::withMessages(['expiryDate' => 'It can\'t expire before it was made.']);
        }

        $rows = [];

        foreach ($rejects as $i => $line) {
            if (blank($line['quantity'] ?? null) && blank($line['reason'] ?? null)) {
                continue;
            }

            $reason = \App\Enums\RejectReason::tryFrom((string) ($line['reason'] ?? ''))
                ?? throw ValidationException::withMessages(["rejects.$i.reason" => 'Choose why these were rejected.']);
            $product->unit->assertQuantity($line['quantity'] ?? '', "rejects.$i.quantity", $product->name);

            if (Quantity::compare($line['quantity'], 0) <= 0) {
                throw ValidationException::withMessages(["rejects.$i.quantity" => 'Enter how many were rejected for this reason.']);
            }

            $rows[] = ['reason' => $reason->value, 'quantity' => Quantity::normalize($line['quantity']), 'note' => filled($line['note'] ?? null) ? mb_substr(trim((string) $line['note']), 0, 255) : null];
        }

        if ($rows !== [] && Quantity::compare(Quantity::sum(array_column($rows, 'quantity')), $rejected) !== 0) {
            throw ValidationException::withMessages(['rejects' => 'The reasons add up to '.Quantity::plain(Quantity::sum(array_column($rows, 'quantity'))).', but '.Quantity::plain(Quantity::normalize($rejected)).' were rejected.']);
        }

        return [$rejected, $rows];
    }

    /**
     * The finished batch of a run whose quantities are on it: the good units (made less
     * rejects) come into stock carrying the materials, the conversion cost and any job
     * worker's charge. A job worker's batch is theirs, owing that charge like a purchase
     * (StockInBuilder posts it); the run's own batch is the shop's, owing nothing.
     *
     * @param  list<array{reason: string, quantity: int|float, note: ?string}>  $rejectRows
     * @param  list<array{product: Product, quantity: int|float, value: float}>  $byproducts  checked (Byproducts::check)
     */
    public static function finish(
        ProductionRun $run, Product $product, float $materials, float $conversion, float $outsideCharge, ?int $jobWorkerId, array $rejectRows, ?int $userId,
        array $byproducts = [],
    ): StockIn {
        $good = Quantity::subtract($run->quantity, $run->rejected_quantity);
        $whole = round($materials + $conversion + $outsideCharge, 2);
        $byValue = Byproducts::total($byproducts);

        if ($byproducts !== [] && $byValue >= $whole) {
            throw ValidationException::withMessages(['byproducts' => 'The by-products come to Rs '.number_format($byValue, 2).', as much as the whole run cost (Rs '
                .number_format($whole, 2).'). Value them at what they really sell for.']);
        }

        $unitCost = round(($whole - $byValue) / (float) $good, 2);
        $batchValue = Quantity::money($unitCost, $good);
        $madeOn = $run->made_on->toDateString();

        $product = Product::withoutGlobalScopes()->whereKey($product->id)->lockForUpdate()->firstOrFail();
        $pending = StockMovements::change($product, $good);
        $owes = $jobWorkerId !== null && $outsideCharge > 0;

        $batch = StockIn::create([
            'shop_id' => $run->shop_id,
            'product_id' => $product->id,
            'vendor_id' => $jobWorkerId,
            'production_run_id' => $run->id,
            'product_name' => $product->name,
            'user_id' => $userId,
            'quantity' => $good,
            'unit' => $product->unit,
            'cost_price' => $unitCost,
            'selling_price' => $product->price,
            'quantity_remaining' => $good,
            // A job worker is owed their charge only; the shop's own run owes nothing.
            'total_cost' => $jobWorkerId !== null ? round($outsideCharge, 2) : $batchValue,
            'payment_status' => $owes ? PaymentStatus::Unpaid : PaymentStatus::Paid,
            'amount_paid' => $jobWorkerId !== null ? 0 : $batchValue,
            'stock_date' => $madeOn,
            'expiry_date' => $run->expiry_date?->toDateString(),
            'note' => $run->work_order_id !== null
                ? ($jobWorkerId !== null ? 'Back from job work' : 'Made in-house').' ('.WorkOrder::withoutGlobalScopes()->find($run->work_order_id)?->reference().', production #'.$run->id.')'
                : 'Made in-house (production #'.$run->id.')',
        ]);

        $pending->log(StockMovementKind::Production, $run, $madeOn, $userId, [
            ['quantity' => $batch->quantity, 'stock_in_id' => $batch->id, 'cost_price' => $batch->cost_price],
        ]);

        foreach ($rejectRows as $row) {
            $run->rejects()->create($row + ['shop_id' => $run->shop_id]);
        }

        foreach ($byproducts as $row) {
            self::byproductBatch($run, $row, $userId);
        }

        $run->update([
            'total_cost' => round($materials, 2), 'conversion_cost' => round($conversion, 2), 'outside_charge' => round($outsideCharge, 2), 'byproduct_value' => $byValue,
        ]);

        return $batch;
    }

    /** @param  array{product: Product, quantity: int|float, value: float}  $row */
    protected static function byproductBatch(ProductionRun $run, array $row, ?int $userId): void
    {
        $product = Product::withoutGlobalScopes()->whereKey($row['product']->id)->lockForUpdate()->firstOrFail();
        $pending = StockMovements::change($product, $row['quantity']);
        $value = Quantity::money($row['value'], $row['quantity']);
        $madeOn = $run->made_on->toDateString();

        $batch = StockIn::create([
            'shop_id' => $run->shop_id, 'product_id' => $product->id, 'production_run_id' => $run->id, 'is_byproduct' => true,
            'product_name' => $product->name, 'user_id' => $userId, 'quantity' => $row['quantity'], 'unit' => $product->unit,
            'cost_price' => $row['value'], 'selling_price' => $product->price, 'quantity_remaining' => $row['quantity'],
            'total_cost' => $value, 'payment_status' => PaymentStatus::Paid, 'amount_paid' => $value, 'stock_date' => $madeOn,
            'note' => 'By-product of production #'.$run->id,
        ]);

        $pending->log(StockMovementKind::Production, $run, $madeOn, $userId, [
            ['quantity' => $batch->quantity, 'stock_in_id' => $batch->id, 'cost_price' => $batch->cost_price],
        ]);
    }

    /**
     * A product's labour and overhead per unit made (a factory's conversion
     * cost), added to every run of it from now on; runs already recorded keep
     * what they were costed at.
     */
    public static function setConversionCost(Product $product, mixed $perUnit): void
    {
        $perUnit = blank($perUnit) ? 0 : $perUnit;

        if (! is_numeric($perUnit) || (float) $perUnit < 0 || (float) $perUnit > 99999999) {
            throw ValidationException::withMessages(['conversionCost' => 'Enter the labour and overhead per unit in rupees, or 0.']);
        }

        $product->update(['conversion_cost' => round((float) $perUnit, 2)]);
    }

    /**
     * A factory's run must find every material in stock: each one is locked
     * and checked before anything is taken, and all that are short are named
     * at once. With stock kept per branch ($pool, Round B) only what that
     * branch holds counts: the run or work order draws on its own branch.
     *
     * @param  array<int, int|float>  $needs  product id => quantity
     */
    public static function assertMaterialsInStock(int $shopId, array $needs, string $errorKey = 'quantity', ?int $pool = null): void
    {
        $short = [];

        foreach (Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', array_keys($needs))->orderBy('name')->lockForUpdate()->get() as $material) {
            $needed = $needs[$material->id];
            $here = \App\Support\BranchStock::held($material, $pool);
            $held = Quantity::compare($here, 0) > 0 ? $here : 0;

            if (Quantity::compare($needed, $held) > 0) {
                $unit = $material->unit->symbol() ?: 'pcs';
                $short[] = $material->name.' (needs '.Quantity::plain($needed).' '.$unit.', '.Quantity::plain($held).' '.$unit.' in stock)';
            }
        }

        if ($short !== []) {
            throw ValidationException::withMessages([$errorKey => 'Not enough materials in stock to make this: '.implode('; ', $short).'. Receive them first, or make fewer.']);
        }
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

            Inspection::withoutGlobalScopes()->where('production_run_id', $run->id)->update(['status' => InspectionStatus::Cancelled->value, 'cancelled_at' => now()]);

            $batches = StockIn::withoutGlobalScopes()->where('production_run_id', $run->id)->where('status', '!=', RecordStatus::Cancelled->value)
                ->orderBy('is_byproduct')->orderBy('id')->lockForUpdate()->get();
            $batch = $batches->firstWhere('is_byproduct', false);

            if ($batches->contains(fn (StockIn $b) => Quantity::compare($b->quantity_remaining, $b->quantity) !== 0)) {
                throw ValidationException::withMessages(['production' => 'Some of what this run made has been sold or written off, so it can\'t be undone. Write off what is left instead.']);
            }

            // Job work: what the job worker is owed is on this batch; once paid it stays.
            if ($batch !== null && $batch->vendor_id !== null && (float) $batch->amount_paid > 0) {
                throw ValidationException::withMessages(['production' => 'The job worker has been paid against this, so it cannot be undone.']);
            }

            // The main batch and every by-product batch leave stock together.
            foreach ($batches as $made) {
                $made->update(['status' => RecordStatus::Cancelled, 'quantity_remaining' => 0, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => 'Production cancelled']);
                $product = Product::withoutGlobalScopes()->whereKey($made->product_id)->lockForUpdate()->first();

                if ($product !== null) {
                    $out = Quantity::subtract(0, $made->quantity);
                    StockMovements::move($product, $out, StockMovementKind::ProductionCancelled, $run, BatchExpiry::today(), $userId, [
                        ['quantity' => $out, 'stock_in_id' => $made->id, 'cost_price' => $made->cost_price],
                    ], filled($reason) ? mb_substr(trim($reason), 0, 255) : null);
                }
            }

            // A work order's materials go back to it, held again (WorkOrders::runCancelled), not to stock.
            if ($run->work_order_id === null) {
                Recipes::giveBack(FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->where('shortfall', false)->get());
                FoodIngredientUse::withoutGlobalScopes()->where('production_run_id', $run->id)->delete();
            }

            $run->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);

            // A work order's completion: its share goes back to work in progress and the order is open again.
            if ($run->work_order_id !== null) {
                WorkOrders::runCancelled($run);
            }
        });
    }
}
