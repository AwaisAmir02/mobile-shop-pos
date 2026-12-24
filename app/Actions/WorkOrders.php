<?php

namespace App\Actions;

use App\Enums\StockMovementKind;
use App\Enums\WorkOrderStatus;
use App\Models\FoodIngredientUse;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\Support\BatchExpiry;
use App\Support\Byproducts;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A factory's work orders (Company group P2): "make 200 almirahs by the 20th",
 * over days, in-house or by a job worker.
 *
 * - Planned: nothing moves.
 * - Issued: materials leave stock for the units issued for (the recipe times
 *   those units, refused when short, the factory rule) or one material at a
 *   time on top. They are held as work in progress: their food_ingredient_uses
 *   rows carry work_order_id and no production_run_id. With a job worker they
 *   are the materials sent out to them.
 * - Completed: each completion is a ProductionRun (work_order_id) that claims
 *   the held materials its units used, the recipe times what was made (good
 *   and rejected); the final one claims everything still held, so what the
 *   order wasted lands on its good units. The finished batch costs those
 *   materials plus the conversion cost (in-house) or the job worker's charge,
 *   which is owed to them on the batch like any purchase.
 *
 * An order keeps the bill of materials it was planned with (recipe), so a
 * change on Production doesn't change orders already on the floor; until
 * anything is issued it can take the new one (useCurrentRecipe). Orders from
 * before that was kept use the product's own. A part planned for a bigger
 * order (ProductionPlans) names it (parent_id); it is an order like any other.
 *
 * Unused materials go back to stock while the order is open; cancelling a
 * completion puts its materials back into work in progress; cancelling the
 * order (with no completions standing) puts every held material back.
 *
 * Ledger: WorkOrderBuilder holds what was issued in Work in Progress, and
 * ProductionRunBuilder moves each completion's materials back to Inventory.
 */
class WorkOrders
{
    /** @param  array{planned_start?: mixed, planned_finish?: mixed, priority?: mixed, sales_order_id?: mixed}  $schedule  WorkOrderSchedule::fields() */
    public static function create(int $shopId, int $productId, mixed $quantity, ?string $dueOn, ?int $jobWorkerId, ?string $note, ?int $userId, array $schedule = [], ?int $parentId = null): WorkOrder
    {
        $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find($productId)
            ?? throw ValidationException::withMessages(['productId' => 'Choose what to make.']);

        $product->unit->assertQuantity($quantity, 'quantity', $product->name);

        if (Quantity::compare($quantity, 0) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Enter how many to make.']);
        }

        $recipe = Recipes::perUnit($product);

        if ($recipe === []) {
            throw ValidationException::withMessages(['productId' => $product->name.' has no recipe yet. Add what one takes on Production first.']);
        }

        if (filled($dueOn) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dueOn)) {
            throw ValidationException::withMessages(['dueOn' => 'Enter a date.']);
        }

        if ($jobWorkerId !== null && ! Vendor::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($jobWorkerId)->exists()) {
            throw ValidationException::withMessages(['jobWorkerId' => 'Choose the job worker from your vendors.']);
        }

        $schedule = WorkOrderSchedule::fields($shopId, $schedule);

        return DB::transaction(function () use ($shopId, $product, $quantity, $dueOn, $jobWorkerId, $note, $userId, $recipe, $schedule, $parentId) {
            $number = (int) WorkOrder::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;

            return WorkOrder::create($schedule + [
                'recipe' => $recipe,
                'parent_id' => $parentId,
                'shop_id' => $shopId,
                'number' => $number,
                'product_id' => $product->id,
                'quantity' => Quantity::normalize($quantity),
                'job_worker_id' => $jobWorkerId,
                'status' => WorkOrderStatus::Planned,
                'due_on' => filled($dueOn) ? $dueOn : null,
                'note' => filled($note) ? mb_substr(trim((string) $note), 0, 500) : null,
                'user_id' => $userId,
            ]);
        });
    }

    /** @return array<int, int|float> what one unit of the order takes: the bill it was planned with */
    public static function perUnit(WorkOrder $order): array
    {
        return $order->recipe ?? ($order->product !== null ? Recipes::perUnit($order->product) : []);
    }

    /** Whether the product's bill of materials has changed since the order was planned. */
    public static function recipeChanged(WorkOrder $order): bool
    {
        if ($order->recipe === null || $order->product === null) {
            return false;
        }

        $now = Recipes::perUnit($order->product);

        return $now !== [] && (count($now) !== count($order->recipe) || collect($now)->contains(fn ($quantity, $id) => Quantity::compare($quantity, $order->recipe[$id] ?? 0) !== 0));
    }

    /** Takes the product's bill of materials as it is now, before anything is issued. */
    public static function useCurrentRecipe(WorkOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $order = self::lockOpen($order);
            $recipe = Recipes::perUnit($order->product);

            if ($order->status !== WorkOrderStatus::Planned || $recipe === []) {
                throw ValidationException::withMessages(['workOrder' => 'Materials are already issued, so this order keeps the bill it was planned with.']);
            }

            $order->update(['recipe' => $recipe]);
        });
    }

    /** Materials for $units more of the product, out of stock into work in progress (or out to the job worker). */
    public static function issue(WorkOrder $order, mixed $units, string $issuedOn, ?int $userId): WorkOrder
    {
        return DB::transaction(function () use ($order, $units, $issuedOn, $userId) {
            $order = self::lockOpen($order);
            $product = $order->product;
            $product->unit->assertQuantity($units, 'issueUnits', $product->name);

            if (Quantity::compare($units, 0) <= 0) {
                throw ValidationException::withMessages(['issueUnits' => 'Enter how many units to issue materials for.']);
            }

            if (Quantity::compare(Quantity::add($order->issued_quantity, $units), $order->quantity) > 0) {
                throw ValidationException::withMessages(['issueUnits' => 'That is more than the '.Quantity::plain($order->quantity).' this order is for. Raise its quantity first.']);
            }

            self::assertDate($issuedOn, 'issuedOn');
            $needs = Recipes::times(self::perUnit($order), $units);
            ProductionRuns::assertMaterialsInStock($order->shop_id, $needs, 'issueUnits', self::pool($order));

            foreach ($needs as $materialId => $needed) {
                Recipes::take((int) $materialId, $needed, $order->shop_id, $issuedOn, ['work_order_id' => $order->id], StockMovementKind::MaterialIssued);
            }

            $order->update([
                'issued_quantity' => Quantity::add($order->issued_quantity, $units),
                'status' => WorkOrderStatus::Issued,
                'issued_at' => $order->issued_at ?? now(),
            ]);

            return $order;
        });
    }

    /** One material on top of the recipe (a spoilt sheet replaced, a top-up of paint). */
    public static function issueExtra(WorkOrder $order, int $materialId, mixed $quantity, string $issuedOn, ?int $userId): WorkOrder
    {
        return DB::transaction(function () use ($order, $materialId, $quantity, $issuedOn, $userId) {
            $order = self::lockOpen($order);
            $material = Product::withoutGlobalScopes()->where('shop_id', $order->shop_id)->find($materialId)
                ?? throw ValidationException::withMessages(['extraMaterialId' => 'Choose the material.']);

            if ($material->id === $order->product_id) {
                throw ValidationException::withMessages(['extraMaterialId' => 'That is what the order makes.']);
            }

            $material->unit->assertQuantity($quantity, 'extraQuantity', $material->name);

            if (Quantity::compare($quantity, 0) <= 0) {
                throw ValidationException::withMessages(['extraQuantity' => 'Enter how much to issue.']);
            }

            self::assertDate($issuedOn, 'issuedOn');
            ProductionRuns::assertMaterialsInStock($order->shop_id, [$material->id => Quantity::normalize($quantity)], 'extraQuantity', self::pool($order));
            Recipes::take($material->id, Quantity::normalize($quantity), $order->shop_id, $issuedOn, ['work_order_id' => $order->id], StockMovementKind::MaterialIssued);

            $order->update(['status' => WorkOrderStatus::Issued, 'issued_at' => $order->issued_at ?? now()]);

            return $order;
        });
    }

    /** Unused material back to stock, from what the order still holds (the latest issued first). */
    public static function returnMaterial(WorkOrder $order, int $materialId, mixed $quantity, ?int $userId): WorkOrder
    {
        return DB::transaction(function () use ($order, $materialId, $quantity) {
            $order = self::lockOpen($order);
            $held = self::held($order)->where('product_id', $materialId)->sortByDesc('id');
            $material = $held->first()?->product
                ?? throw ValidationException::withMessages(['returnMaterialId' => 'This order holds none of that.']);

            $material->unit->assertQuantity($quantity, 'returnQuantity', $material->name);
            $holding = Quantity::sum($held->pluck('quantity')->all());

            if (Quantity::compare($quantity, 0) <= 0 || Quantity::compare($quantity, $holding) > 0) {
                throw ValidationException::withMessages(['returnQuantity' => 'Enter up to the '.Quantity::plain($holding).' this order holds.']);
            }

            $left = Quantity::normalize($quantity);
            $back = [];

            foreach ($held as $use) {
                if (Quantity::compare($left, 0) <= 0) {
                    break;
                }

                $back[] = Quantity::compare($use->quantity, $left) <= 0 ? $use : self::split($use, $left);
                $left = Quantity::subtract($left, end($back)->quantity);
            }

            Recipes::giveBack($back, StockMovementKind::MaterialReturned);
            $order->touch();

            return $order;
        });
    }

    /**
     * Units finished: $made in all, $rejected of them rejected. $final closes the order and
     * takes everything it still holds; $outsideCharge is the job worker's bill for the work.
     *
     * @param  list<array{reason?: mixed, quantity?: mixed, note?: mixed}>  $rejects
     * @param  list<array{product_id?: mixed, quantity?: mixed, value?: mixed}>  $byproducts  what else came out, valued per unit (Support\Byproducts)
     */
    public static function complete(
        WorkOrder $order, mixed $made, mixed $rejected, array $rejects, string $madeOn, ?string $expiryDate, bool $final, mixed $outsideCharge, ?string $note, ?int $userId,
        array $byproducts = [],
    ): ProductionRun {
        return DB::transaction(function () use ($order, $made, $rejected, $rejects, $madeOn, $expiryDate, $final, $outsideCharge, $note, $userId, $byproducts) {
            $order = self::lockOpen($order);
            $product = $order->product;

            if ($order->status !== WorkOrderStatus::Issued) {
                throw ValidationException::withMessages(['made' => 'Issue the materials first.']);
            }

            [$rejected, $rejectRows] = ProductionRuns::checkMade($product, $made, $rejected, $rejects, $madeOn, $expiryDate);
            $byproducts = Byproducts::check($order->shop_id, $product->id, $byproducts);
            $charge = 0.0;

            if ($order->job_worker_id !== null) {
                if (! is_numeric($outsideCharge) || (float) $outsideCharge < 0 || (float) $outsideCharge > 9999999999) {
                    throw ValidationException::withMessages(['outsideCharge' => 'Enter what the job worker charged for this work, or 0.']);
                }

                $charge = round((float) $outsideCharge, 2);
            }

            $run = ProductionRun::create([
                'shop_id' => $order->shop_id,
                'product_id' => $product->id,
                'work_order_id' => $order->id,
                'quantity' => Quantity::normalize($made),
                'rejected_quantity' => Quantity::normalize($rejected),
                'made_on' => $madeOn,
                'expiry_date' => filled($expiryDate) ? $expiryDate : null,
                'note' => filled($note) ? mb_substr(trim((string) $note), 0, 255) : null,
                'user_id' => $userId,
            ]);

            $claimed = self::claim($order, $run, $final ? null : Recipes::times(self::perUnit($order), $made));
            $materials = round($claimed->sum(fn (FoodIngredientUse $use) => $use->value()), 2);
            // Done by the job worker: their charge is the work; in-house it is the product's conversion cost.
            $conversion = $order->job_worker_id === null ? Quantity::money((float) $product->conversion_cost, $made) : 0.0;

            ProductionRuns::finish($run, $product, $materials, $conversion, $charge, $order->job_worker_id, $rejectRows, $userId, $byproducts);

            if ($final) {
                $order->update(['status' => WorkOrderStatus::Completed, 'completed_at' => now()]);
            }

            $order->touch();

            return $run->fresh();
        });
    }

    /** A completion was cancelled (ProductionRuns::cancel): its materials are held again and the order reopens. */
    public static function runCancelled(ProductionRun $run): void
    {
        FoodIngredientUse::withoutGlobalScopes()->where('work_order_id', $run->work_order_id)->where('production_run_id', $run->id)->update(['production_run_id' => null]);
        $order = WorkOrder::withoutGlobalScopes()->whereKey($run->work_order_id)->lockForUpdate()->first();

        if ($order !== null) {
            if ($order->status === WorkOrderStatus::Completed) {
                $order->update(['status' => WorkOrderStatus::Issued, 'completed_at' => null]);
            }

            $order->touch();
        }
    }

    /** Called off: everything it holds goes back to stock. Its completions are cancelled first. */
    public static function cancel(WorkOrder $order, ?string $reason, ?int $userId): void
    {
        DB::transaction(function () use ($order, $reason) {
            $order = self::lockOpen($order);

            if (ProductionRun::withoutGlobalScopes()->where('work_order_id', $order->id)->where('status', '!=', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['workOrder' => 'Some of this order has been completed. Cancel those completions first (on Production), or complete the order.']);
            }

            Recipes::giveBack(self::held($order), StockMovementKind::MaterialReturned);

            $order->update(['status' => WorkOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => filled($reason) ? mb_substr(trim((string) $reason), 0, 255) : null]);
        });
    }

    /**
     * Work in progress: what was issued, what completions took, what is held, by material.
     *
     * @return array{issued: float, completed: float, held: float, materials: list<array{product: Product, quantity: string|int|float, value: float}>}
     */
    public static function figures(WorkOrder $order): array
    {
        $uses = FoodIngredientUse::withoutGlobalScopes()->with('product')->where('work_order_id', $order->id)->where('shortfall', false)->get();
        $held = $uses->whereNull('production_run_id');
        $activeRuns = ProductionRun::withoutGlobalScopes()->where('work_order_id', $order->id)->where('status', '!=', 'cancelled')->pluck('id')->all();

        return [
            'issued' => round($uses->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
            'completed' => round($uses->whereIn('production_run_id', $activeRuns)->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
            'held' => round($held->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
            'materials' => $held->groupBy('product_id')->map(fn (Collection $rows) => [
                'product' => $rows->first()->product,
                'quantity' => Quantity::sum($rows->pluck('quantity')->all()),
                'value' => round($rows->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
            ])->sortBy(fn (array $row) => $row['product']->name)->values()->all(),
        ];
    }

    /** What the order still holds, unclaimed by any completion. */
    public static function held(WorkOrder $order): Collection
    {
        return FoodIngredientUse::withoutGlobalScopes()->with('product')
            ->where('work_order_id', $order->id)->whereNull('production_run_id')->where('shortfall', false)
            ->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Gives $run the held materials it used, oldest issue first: $needs of each (product id =>
     * quantity), as far as the order holds them, or everything held when $needs is null.
     */
    protected static function claim(WorkOrder $order, ProductionRun $run, ?array $needs): Collection
    {
        $claimed = collect();

        foreach (self::held($order) as $use) {
            if ($needs === null) {
                $use->update(['production_run_id' => $run->id]);
                $claimed->push($use);

                continue;
            }

            $want = $needs[$use->product_id] ?? 0;

            if (Quantity::compare($want, 0) <= 0) {
                continue;
            }

            $part = Quantity::compare($use->quantity, $want) <= 0 ? $use : self::split($use, $want);
            $part->update(['production_run_id' => $run->id]);
            $claimed->push($part);
            $needs[$use->product_id] = Quantity::subtract($want, $part->quantity);
        }

        return $claimed;
    }

    /** Splits $quantity off a held row into a row of its own (same batch and cost), and returns it. */
    protected static function split(FoodIngredientUse $use, int|float|string $quantity): FoodIngredientUse
    {
        $use->update(['quantity' => Quantity::subtract($use->quantity, $quantity)]);

        return FoodIngredientUse::create($use->only(['shop_id', 'work_order_id', 'product_id', 'stock_in_id', 'cost_price', 'used_on']) + ['quantity' => Quantity::normalize($quantity)])->setRelation('product', $use->product);
    }

    protected static function lockOpen(WorkOrder $order): WorkOrder
    {
        $order = WorkOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();

        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['workOrder' => 'This work order is '.strtolower($order->status->label()).'.']);
        }

        return $order;
    }

    protected static function assertDate(string $date, string $key): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today()) {
            throw ValidationException::withMessages([$key => 'Enter a date, today or earlier.']);
        }
    }

    /** Round B: an order draws its materials from its own branch's stock, when stock is kept per branch. */
    protected static function pool(WorkOrder $order): ?int
    {
        return \App\Support\BranchStock::pool((int) $order->shop_id, (int) ($order->branch_id ?? \App\Support\BranchContext::current()->mainBranchIdFor((int) $order->shop_id)));
    }
}
