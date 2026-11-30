<?php

namespace App\ReportQueries;

use App\Enums\FoodItemStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Models\Employee;
use App\Models\FoodIngredientUse;
use App\Models\FoodOrderItem;
use App\Models\Product;
use App\Models\StockIn;
use App\Services\Billing\Entitlements;
use App\Support\Quantity;
use App\Support\Tips;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Food Reports screen (Food group P1), one period: what sold item by
 * item with its recipe cost, bills by order type, the service charge, sales
 * tax and tips on them, kitchen voids, and food cost: ingredients that
 * really left stock against what recipes wanted but stock didn't hold
 * (the shortfall, valued at last cost, never taken or posted; see
 * App\Actions\Recipes).
 *
 * Sales tax here is what the shop's own rates put on its bills, as a total
 * to check its own return against. It is not a tax authority's figure.
 */
class FoodReport
{
    public function __construct(protected int $shopId, protected string $from, protected string $to) {}

    /** @return Collection<int, object{name: string, quantity: float, sales: float, cost: float}> */
    public function items(): Collection
    {
        return $this->lines()
            ->selectRaw('sale_items.product_name as name, SUM(sale_items.quantity) as quantity, SUM(sale_items.line_total) as sales, SUM(COALESCE(sale_items.line_cost, ROUND(COALESCE(sale_items.cost_price, 0) * sale_items.quantity, 2))) as cost')
            ->groupBy('sale_items.product_name')
            ->orderByDesc('sales')
            ->get()
            ->map(fn ($row) => (object) ['name' => $row->name, 'quantity' => (float) $row->quantity, 'sales' => round((float) $row->sales, 2), 'cost' => round((float) $row->cost, 2)]);
    }

    /** @return array{bills: int, items: float, service_charge: float, tax: float, tips: float, delivery: float, total: float} */
    public function totals(): array
    {
        $row = $this->sales()->selectRaw('COUNT(*) as bills, SUM(subtotal - discount_amount) as items, SUM(service_charge) as service_charge, SUM(tax_amount) as tax, SUM(tip_amount) as tips, SUM(delivery_charge) as delivery, SUM(total) as total')->first();

        return [
            'bills' => (int) ($row->bills ?? 0),
            'items' => round((float) ($row->items ?? 0), 2),
            'service_charge' => round((float) ($row->service_charge ?? 0), 2),
            'tax' => round((float) ($row->tax ?? 0), 2),
            'tips' => round((float) ($row->tips ?? 0), 2),
            'delivery' => round((float) ($row->delivery ?? 0), 2),
            'total' => round((float) ($row->total ?? 0), 2),
        ];
    }

    /** @return Collection<int, object{type: ?string, bills: int, total: float}> */
    public function byOrderType(): Collection
    {
        return $this->sales()
            ->leftJoin('food_orders', 'food_orders.id', '=', 'sales.food_order_id')
            ->selectRaw('food_orders.order_type as type, COUNT(*) as bills, SUM(sales.total) as total')
            ->groupBy('food_orders.order_type')
            ->get()
            ->map(fn ($row) => (object) ['type' => $row->type, 'bills' => (int) $row->bills, 'total' => round((float) $row->total, 2)]);
    }

    /**
     * Sales tax by the rate charged (the cash and the card rate), with what it was charged on.
     *
     * @return Collection<int, object{rate: float, bills: int, tax: float, inclusive: bool}>
     */
    public function taxByRate(): Collection
    {
        return $this->sales()->where('tax_amount', '>', 0)
            ->selectRaw('tax_rate as rate, tax_inclusive as inclusive, COUNT(*) as bills, SUM(tax_amount) as tax')
            ->groupBy('tax_rate', 'tax_inclusive')
            ->orderBy('tax_rate')
            ->get()
            ->map(fn ($row) => (object) ['rate' => (float) $row->rate, 'inclusive' => (bool) $row->inclusive, 'bills' => (int) $row->bills, 'tax' => round((float) $row->tax, 2)]);
    }

    /** @return Collection<int, object{name: string, amount: float, count: int}> */
    public function tips(): Collection
    {
        $names = Employee::withoutGlobalScopes()->where('shop_id', $this->shopId)->pluck('name', 'id');

        return (new Tips)->byEmployee($this->shopId, $this->from, $this->to)
            ->map(fn (array $row) => (object) ['name' => $names[$row['employee_id']] ?? 'Staff', 'amount' => $row['amount'], 'count' => $row['count']]);
    }

    /** @return Collection<int, FoodOrderItem> */
    public function voids(): Collection
    {
        return FoodOrderItem::withoutGlobalScopes()->with(['order' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $this->shopId)
            ->where('status', FoodItemStatus::Void->value)
            ->whereBetween('voided_at', [Carbon::parse($this->from, Entitlements::TIMEZONE)->startOfDay()->utc(), Carbon::parse($this->to, Entitlements::TIMEZONE)->endOfDay()->utc()])
            ->orderByDesc('voided_at')
            ->get();
    }

    /**
     * Each ingredient: what recipes took from stock and what they wanted that stock didn't hold.
     *
     * @return Collection<int, object{name: string, unit: string, used: float, used_value: float, short: float, short_value: float, expired_used: float}>
     */
    public function ingredients(): Collection
    {
        $uses = FoodIngredientUse::withoutGlobalScopes()->where('shop_id', $this->shopId)->whereBetween('used_on', [$this->from, $this->to])->get();
        $expired = StockIn::withoutGlobalScopes()->whereIn('id', $uses->pluck('stock_in_id')->filter()->unique())->whereNotNull('expiry_date')->get()->keyBy('id');
        $products = Product::withoutGlobalScopes()->whereIn('id', $uses->pluck('product_id')->unique())->get()->keyBy('id');

        return $uses->groupBy('product_id')->map(function (Collection $rows, $productId) use ($products, $expired) {
            $product = $products->get($productId);
            $taken = $rows->where('shortfall', false);
            $short = $rows->where('shortfall', true);

            return (object) [
                'name' => $product?->name ?? 'Removed product',
                'unit' => $product?->unit?->symbol() ?? '',
                'used' => (float) Quantity::sum($taken->pluck('quantity')),
                'used_value' => round($taken->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
                'short' => (float) Quantity::sum($short->pluck('quantity')),
                'short_value' => round($short->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
                'expired_used' => (float) Quantity::sum($taken->filter(fn (FoodIngredientUse $use) => ($batch = $expired->get($use->stock_in_id)) !== null && $batch->expiry_date->toDateString() < $use->used_on->toDateString())->pluck('quantity')),
            ];
        })->sortByDesc(fn ($row) => $row->used_value + $row->short_value)->values();
    }

    /** @return array{sales: float, cost: float, shortfall: float, percent: ?float} menu items' recipe cost (and any shortfall) against their sales */
    public function foodCost(): array
    {
        $menu = $this->lines()->where('sale_items.line_kind', SaleLineKind::Menu->value);
        $sales = round((float) (clone $menu)->sum('sale_items.line_total'), 2);
        $cost = round((float) (clone $menu)->sum('sale_items.line_cost'), 2);
        // Bills only: a production run's ingredients become stock, costed when that stock sells.
        $shortfall = round(FoodIngredientUse::withoutGlobalScopes()->where('shop_id', $this->shopId)->whereNotNull('sale_id')->where('shortfall', true)->whereBetween('used_on', [$this->from, $this->to])->get()->sum(fn (FoodIngredientUse $use) => $use->value()), 2);

        return ['sales' => $sales, 'cost' => $cost, 'shortfall' => $shortfall, 'percent' => $sales > 0 ? round(($cost + $shortfall) / $sales * 100, 1) : null];
    }

    protected function sales(): \Illuminate\Database\Query\Builder
    {
        return DB::table('sales')
            ->where('sales.shop_id', $this->shopId)
            // A food bill: from an order, a cake or an event, or a delivery platform's order billed under its own source (P2).
            ->where(fn ($q) => $q->where('sales.source', SaleSource::FoodOrder->value)->orWhereNotNull('sales.food_order_id'))
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->whereDate('sales.created_at', '>=', $this->from)->whereDate('sales.created_at', '<=', $this->to);
    }

    protected function lines(): \Illuminate\Database\Query\Builder
    {
        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.shop_id', $this->shopId)
            ->where(fn ($q) => $q->where('sales.source', SaleSource::FoodOrder->value)->orWhereNotNull('sales.food_order_id'))
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->whereIn('sale_items.line_kind', [SaleLineKind::Menu->value, SaleLineKind::Product->value])
            ->whereDate('sales.created_at', '>=', $this->from)->whereDate('sales.created_at', '<=', $this->to);
    }
}
