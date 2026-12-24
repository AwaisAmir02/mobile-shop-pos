<?php

namespace App\Actions;

use App\Enums\RecipeOwner;
use App\Enums\RecordStatus;
use App\Enums\SaleLineKind;
use App\Models\DealItem;
use App\Models\FoodIngredientUse;
use App\Models\FoodOrderItem;
use App\Models\MenuItem;
use App\Models\Product;
use App\Models\RecipeLine;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Enums\StockMovementKind;
use App\Support\BatchExpiry;
use App\Support\BillOfMaterials;
use App\Support\BranchStock;
use App\Models\StockIn;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Recipes and the stock they take (Food group P1): a menu item's recipe, an
 * add-on's own recipe ("extra cheese"), a deal's parts, a bakery product's
 * recipe for one unit of it (ProductionRuns), and the products a service uses
 * up each time it is done (a salon's colour, a workshop's AC gas). A service
 * follows the kitchen's rule below: what was used is taken, never refused.
 *
 * Stock is taken when the bill is made (ServiceLines::record, for menu lines)
 * or the production run is recorded, never when the kitchen ticket prints.
 *
 * NEVER BLOCK THE KITCHEN. A retail sale is refused when stock is short
 * (CreateSale), because the shop is about to hand over goods it doesn't
 * have. A kitchen has already cooked and served the food by the time it is
 * billed, and its ingredient records are rarely exact (a sack of flour opened
 * before its Stock In was typed), so refusing the bill would only stop the
 * shop recording the money. So here, by the owner's decision (2026-11-28):
 * what stock holds is taken, batch by batch, in the shop's sell order; what
 * it doesn't hold is written down as a shortfall, valued at the ingredient's
 * last cost, and shown on the food-cost report. A shortfall is never taken
 * from stock (stock can't go below zero) and never posted: the bill's cost
 * is what really left stock, so Inventory in the ledger keeps matching the
 * batches. Expired batches are drawn like any other (the kitchen used them);
 * the report lists them.
 *
 * Exactness: what a draw is worth is the batch's value before less its
 * value after (each rounded once, as LedgerOpening::inventoryValue rounds
 * them), not cost x quantity, so the ledger's Inventory and the batches agree
 * to the paisa however many small draws there are. The menu line keeps that
 * exact figure in sale_items.line_cost.
 */
class Recipes
{
    /**
     * The ingredients that $quantity of a menu item takes, with its add-ons, as product id => quantity.
     *
     * @param  list<int>  $optionIds
     * @return array<int, int|float>
     */
    public static function needsFor(?MenuItem $item, array $optionIds, int|float $quantity, int $depth = 0): array
    {
        $needs = [];

        if ($item === null || $depth > 2) {
            return $needs;
        }

        foreach (self::lines(RecipeOwner::MenuItem, [$item->id]) as $line) {
            $needs[$line->product_id] = Quantity::add($needs[$line->product_id] ?? 0, Quantity::normalize((float) $line->quantity * (float) $quantity));
        }

        foreach (self::lines(RecipeOwner::ModifierOption, $optionIds) as $line) {
            $needs[$line->product_id] = Quantity::add($needs[$line->product_id] ?? 0, Quantity::normalize((float) $line->quantity * (float) $quantity));
        }

        if ($item->is_deal) {
            foreach (DealItem::withoutGlobalScopes()->where('deal_id', $item->id)->with(['menuItem' => fn ($q) => $q->withoutGlobalScopes()])->get() as $part) {
                foreach (self::needsFor($part->menuItem, [], (int) $part->quantity * $quantity, $depth + 1) as $productId => $qty) {
                    $needs[$productId] = Quantity::add($needs[$productId] ?? 0, $qty);
                }
            }
        }

        return $needs;
    }

    /** @return array<int, int|float> product id => quantity for $quantity units of a finished product */
    public static function needsForProduct(Product $product, int|float|string $quantity): array
    {
        return self::times(self::perUnit($product), $quantity);
    }

    /** @return array<int, int|float> what one of a finished product takes */
    public static function perUnit(Product $product): array
    {
        $needs = [];

        foreach (self::lines(RecipeOwner::Product, [$product->id]) as $line) {
            $needs[$line->product_id] = Quantity::add($needs[$line->product_id] ?? 0, $line->quantity);
        }

        return $needs;
    }

    /**
     * @param  array<int, int|float|string>  $perUnit
     * @return array<int, int|float>
     */
    public static function times(array $perUnit, int|float|string $quantity): array
    {
        return array_map(fn ($one) => Quantity::normalize((float) $one * (float) $quantity), $perUnit);
    }

    /**
     * Replaces a recipe: [{product_id, quantity}], blank rows dropped. An
     * ingredient must be one of the shop's stock products, and a finished
     * product can't be its own ingredient. Nor, in a factory, whose parts
     * have bills of their own, can it be one further down, or make a product
     * go deeper than BillOfMaterials::MAX_LEVELS.
     *
     * @param  list<array{product_id?: mixed, quantity?: mixed}>  $rows
     */
    public static function save(int $shopId, RecipeOwner $owner, int $ownerId, array $rows): void
    {
        $clean = [];
        $rowOf = [];

        foreach (array_values($rows) as $i => $row) {
            if (blank($row['product_id'] ?? null) && blank($row['quantity'] ?? null)) {
                continue;
            }

            $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) ($row['product_id'] ?? 0));

            if ($product === null) {
                throw ValidationException::withMessages(["recipe.{$i}.product_id" => 'Choose an ingredient from your stock.']);
            }

            if ($owner === RecipeOwner::Product && $product->id === $ownerId) {
                throw ValidationException::withMessages(["recipe.{$i}.product_id" => 'A product can\'t be made from itself.']);
            }

            $quantity = $row['quantity'] ?? null;

            if (! is_numeric($quantity) || Quantity::compare($quantity, 0) <= 0 || ! Quantity::fitsScale($quantity)) {
                throw ValidationException::withMessages(["recipe.{$i}.quantity" => 'How much of '.$product->name.' does it take? Above zero, up to 3 decimals.']);
            }

            $clean[$product->id] = Quantity::add($clean[$product->id] ?? 0, Quantity::normalize($quantity));
            $rowOf[$product->id] ??= $i;
        }

        if ($owner === RecipeOwner::Product && $clean !== [] && ProductionRuns::refusesShortage(Shop::findOrFail($shopId))) {
            self::assertLevels($shopId, $ownerId, $clean, $rowOf);
        }

        RecipeLine::withoutGlobalScopes()->where('shop_id', $shopId)->where('recipeable_type', $owner->value)->where('recipeable_id', $ownerId)->delete();

        foreach ($clean as $productId => $quantity) {
            RecipeLine::create(['shop_id' => $shopId, 'recipeable_type' => $owner, 'recipeable_id' => $ownerId, 'product_id' => $productId, 'quantity' => $quantity]);
        }
    }

    /**
     * @param  array<int, int|float>  $perUnit
     * @param  array<int, int>  $rowOf  product id => the row it was typed on
     */
    protected static function assertLevels(int $shopId, int $ownerId, array $perUnit, array $rowOf): void
    {
        $bills = BillOfMaterials::of($shopId)->with($ownerId, $perUnit);

        foreach (array_keys($perUnit) as $partId) {
            if ($bills->reaches($partId, $ownerId)) {
                $names = Product::withoutGlobalScopes()->whereIn('id', [$partId, $ownerId])->pluck('name', 'id');

                throw ValidationException::withMessages(["recipe.{$rowOf[$partId]}.product_id" => $names[$partId].' is itself made from '.$names[$ownerId].', so it can\'t go into it.']);
            }
        }

        if ($bills->deepestThrough($ownerId) > BillOfMaterials::MAX_LEVELS) {
            throw ValidationException::withMessages(['recipe.0.product_id' => 'That would make a product go more than '.BillOfMaterials::MAX_LEVELS.' levels deep.']);
        }
    }

    /** @return array<int, int|float> product id => quantity that $quantity of a service uses up */
    public static function needsForService(int $serviceItemId, int|float $quantity): array
    {
        $needs = [];

        foreach (self::lines(RecipeOwner::ServiceItem, [$serviceItemId]) as $line) {
            $needs[$line->product_id] = Quantity::add($needs[$line->product_id] ?? 0, Quantity::normalize((float) $line->quantity * (float) $quantity));
        }

        return $needs;
    }

    /** Whether a bill has a line that takes stock this way: a menu line, or a service that uses products. */
    public static function takesStock(Sale $sale): bool
    {
        $lines = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id);

        return (clone $lines)->where('line_kind', SaleLineKind::Menu->value)->exists()
            || RecipeLine::withoutGlobalScopes()
                ->where('recipeable_type', RecipeOwner::ServiceItem->value)
                ->whereIn('recipeable_id', (clone $lines)->where('line_kind', SaleLineKind::Service->value)->whereNotNull('service_item_id')->select('service_item_id'))
                ->exists();
    }

    /**
     * After CreateSale saved a bill: each menu line takes its recipe from
     * stock, and each service line the products its service uses, and keeps
     * the exact cost of what was taken (line_cost) and that cost per unit
     * (cost_price, for the per-item reports). A menu line with no recipe costs
     * nothing and takes nothing; a service with no products is left as it was.
     */
    public static function takeForSale(Sale $sale): void
    {
        $date = Carbon::parse($sale->created_at)->toDateString();

        foreach (SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->where('line_kind', SaleLineKind::Service->value)->whereNotNull('service_item_id')->orderBy('id')->get() as $item) {
            $needs = self::needsForService((int) $item->service_item_id, Quantity::normalize($item->quantity));

            if ($needs === []) {
                continue;
            }

            $cost = 0.0;

            foreach ($needs as $productId => $quantity) {
                $cost += self::take((int) $productId, $quantity, $sale->shop_id, $date, ['sale_id' => $sale->id, 'sale_item_id' => $item->id], StockMovementKind::ServiceUse);
            }

            $item->forceFill(['line_cost' => round($cost, 2), 'cost_price' => round($cost / max(1, (float) $item->quantity), 2)])->save();
        }

        $items = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->where('line_kind', SaleLineKind::Menu->value)->orderBy('id')->get();

        foreach ($items as $item) {
            $orderItem = $item->food_order_item_id !== null ? FoodOrderItem::withoutGlobalScopes()->find($item->food_order_item_id) : null;
            $menuItem = $item->menu_item_id !== null ? MenuItem::withoutGlobalScopes()->find($item->menu_item_id) : null;
            $cost = 0.0;

            foreach (self::needsFor($menuItem, $orderItem?->optionIds() ?? [], Quantity::normalize($item->quantity)) as $productId => $quantity) {
                $cost += self::take((int) $productId, $quantity, $sale->shop_id, $date, ['sale_id' => $sale->id, 'sale_item_id' => $item->id]);
            }

            $cost = round($cost, 2);
            $item->forceFill([
                'line_cost' => $cost,
                'cost_price' => (float) $item->quantity > 0 ? round($cost / (float) $item->quantity, 2) : 0,
            ])->save();
        }
    }

    /** CancelSale: what the bill took goes back to the batches it came from. Shortfalls were never taken. */
    public static function giveBackForSale(Sale $sale): void
    {
        $uses = FoodIngredientUse::withoutGlobalScopes()->where('sale_id', $sale->id)->where('shortfall', false)->get();
        $services = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->where('line_kind', SaleLineKind::Service->value)->pluck('id')->all();
        [$forServices, $forMenu] = $uses->partition(fn (FoodIngredientUse $use) => in_array($use->sale_item_id, $services, false));

        self::giveBack($forMenu);
        self::giveBack($forServices, StockMovementKind::ServiceUseReturned);
    }

    /**
     * Takes $quantity of an ingredient from stock (what it holds; the rest is a
     * shortfall), writing a use row per batch. Returns what was taken is worth.
     *
     * @param  array{sale_id?: int, sale_item_id?: int, production_run_id?: int, work_order_id?: int, maintenance_part_id?: int}  $for
     */
    public static function take(int $productId, int|float $quantity, int $shopId, string $date, array $for, StockMovementKind $kind = StockMovementKind::RecipeUse): float
    {
        $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($productId)->lockForUpdate()->first();

        if ($product === null) {
            return 0.0;
        }

        // Round B: a recipe or a material draws on the stock of its document's branch (the sale's, the
        // production run's, the work order's); what that branch lacks is a shortfall, as before.
        $document = self::documentFor($for, $product);
        $pool = BranchStock::pool($shopId, OpeningStock::branchOf($document, $product));
        $held = BranchStock::held($product, $pool);
        $available = Quantity::compare($held, 0) > 0 ? $held : 0;
        $taking = Quantity::compare($quantity, $available) > 0 ? $available : Quantity::normalize($quantity);
        $short = Quantity::subtract($quantity, $taking);
        $value = 0.0;
        $slices = [];

        if (Quantity::compare($taking, 0) > 0) {
            // A branch's opening stock is what "stock no batch covers" used to be, and is valued the same way.
            $batchesBefore = Quantity::sum(StockIn::withoutGlobalScopes()->where('product_id', $product->id)->where('status', '!=', RecordStatus::Cancelled->value)->costed()->pluck('quantity_remaining'));
            $uncoveredBefore = Quantity::subtract($product->stock_quantity, $batchesBefore);
            $openingIds = StockIn::openingIdsFor($product->id)->pluck('id')->all();

            foreach (ConsumeStockFifo::handle($product, $taking, $pool) as $allocation) {
                $cost = $allocation['cost_price'];

                if ($allocation['stock_in_id'] !== null && ! in_array($allocation['stock_in_id'], $openingIds, false)) {
                    $after = StockIn::withoutGlobalScopes()->whereKey($allocation['stock_in_id'])->value('quantity_remaining');
                    $worth = Quantity::money($cost ?? 0, Quantity::add($after, $allocation['quantity'])) - Quantity::money($cost ?? 0, $after);
                } else {
                    $worth = Quantity::money($cost ?? 0, $uncoveredBefore) - Quantity::money($cost ?? 0, Quantity::subtract($uncoveredBefore, $allocation['quantity']));
                    $uncoveredBefore = Quantity::subtract($uncoveredBefore, $allocation['quantity']);
                }

                $worth = round($worth, 2);
                $value += $worth;

                FoodIngredientUse::create($for + [
                    'shop_id' => $shopId,
                    'product_id' => $product->id,
                    'stock_in_id' => $allocation['stock_in_id'],
                    'quantity' => $allocation['quantity'],
                    'cost_price' => $cost,
                    'used_on' => $date,
                ]);

                $slices[] = ['quantity' => Quantity::subtract(0, $allocation['quantity']), 'stock_in_id' => $allocation['stock_in_id'], 'cost_price' => $cost, 'line_id' => $for['sale_item_id'] ?? null];
            }

            StockMovements::move($product, Quantity::subtract(0, $taking), $kind, $document, $date, auth()->id(), $slices);
        }

        if (Quantity::compare($short, 0) > 0) {
            FoodIngredientUse::create($for + [
                'shop_id' => $shopId,
                'product_id' => $product->id,
                'stock_in_id' => null,
                'quantity' => $short,
                'cost_price' => self::lastCost($product),
                'shortfall' => true,
                'used_on' => $date,
            ]);
        }

        return round($value, 2);
    }

    /**
     * Puts taken stock back to the exact batch (or the product's own stock) it
     * came from, the RestoreStockFifo rule, and deletes the use rows.
     *
     * @param  iterable<FoodIngredientUse>  $uses
     */
    public static function giveBack(iterable $uses, StockMovementKind $kind = StockMovementKind::RecipeReturned): void
    {
        foreach ($uses as $use) {
            $batchId = $use->stock_in_id;

            if ($batchId !== null) {
                StockIn::withoutGlobalScopes()->whereKey($batchId)->lockForUpdate()->first()?->increment('quantity_remaining', Quantity::normalize($use->quantity));
            }

            $product = Product::withoutGlobalScopes()->whereKey($use->product_id)->lockForUpdate()->first();

            if ($product !== null) {
                $back = Quantity::normalize($use->quantity);
                $document = self::documentFor($use->only(['sale_id', 'production_run_id', 'work_order_id', 'maintenance_part_id']), $product);

                // Taken before every unit had a batch: back to the opening stock of the document's branch.
                if ($batchId === null) {
                    $batchId = OpeningStock::add($product, $back, OpeningStock::branchOf($document, $product))->id;
                }

                StockMovements::move($product, $back, $kind, $document, BatchExpiry::today(), auth()->id(), [
                    ['quantity' => $back, 'stock_in_id' => $batchId, 'cost_price' => $use->cost_price, 'line_id' => $use->sale_item_id],
                ]);
            }
        }

        foreach ($uses as $use) {
            $use->delete();
        }
    }

    /** The bill or production run an ingredient was taken for, for its stock movement; the ingredient itself if neither is left. */
    protected static function documentFor(array $for, Product $product): \Illuminate\Database\Eloquent\Model
    {
        return match (true) {
            ! empty($for['sale_id']) => Sale::withoutGlobalScopes()->find($for['sale_id']) ?? $product,
            ! empty($for['production_run_id']) => \App\Models\ProductionRun::withoutGlobalScopes()->find($for['production_run_id']) ?? $product,
            ! empty($for['work_order_id']) => \App\Models\WorkOrder::withoutGlobalScopes()->find($for['work_order_id']) ?? $product,
            ! empty($for['maintenance_part_id']) => \App\Models\MaintenancePart::withoutGlobalScopes()->find($for['maintenance_part_id']) ?? $product,
            default => $product,
        };
    }

    /** The cost a shortfall is valued at: the newest batch's, else the product's own. */
    public static function lastCost(Product $product): ?float
    {
        $cost = StockIn::withoutGlobalScopes()->where('product_id', $product->id)->where('status', '!=', RecordStatus::Cancelled->value)->whereNotNull('cost_price')->orderByDesc('stock_date')->orderByDesc('id')->value('cost_price');

        return $cost !== null ? (float) $cost : ($product->cost_price !== null ? (float) $product->cost_price : null);
    }

    /** @param  list<int>  $ownerIds */
    protected static function lines(RecipeOwner $owner, array $ownerIds): \Illuminate\Support\Collection
    {
        if ($ownerIds === []) {
            return collect();
        }

        return RecipeLine::withoutGlobalScopes()->where('recipeable_type', $owner->value)->whereIn('recipeable_id', $ownerIds)->orderBy('id')->get();
    }
}
