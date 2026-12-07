<?php

namespace App\ReportQueries;

use App\Enums\StockLevel;
use App\Models\MainCategory;
use App\Models\Product;
use App\Services\TableExportService;
use App\Support\Quantity;
use App\Support\StockValuation;
use Illuminate\Database\Eloquent\Builder;

/**
 * Stock in Hand: every product's stock today, with what it is worth at cost
 * and at selling price (StockValuation, the same figures as the Products
 * report's totals), subtotalled by category, and narrowed to low or out of
 * stock. Archived products hold no stock and are left out.
 *
 * Stock is the whole shop's, or with stock kept per branch (Round B) the
 * branch being looked at (BranchStock::viewingPool()). Stock on a past date
 * needs a record of every movement, which the shop doesn't keep yet, so this
 * is always today.
 */
class StockReport
{
    /** @var list<array<string, mixed>>|null */
    protected ?array $rowsCache = null;

    public function __construct(
        protected string $search = '',
        protected string $category = '',
        protected ?StockLevel $level = null,
    ) {}

    /** The branch whose stock this is, or null for the shop's. */
    protected function pool(): ?int
    {
        $shopId = \Illuminate\Support\Facades\Auth::user()?->shop_id;

        return $shopId ? \App\Support\BranchStock::viewingPool((int) $shopId) : null;
    }

    public function query(): Builder
    {
        $pool = $this->pool();
        [$held, $bindings] = $pool !== null ? \App\Support\BranchStock::heldSql($pool) : ['products.stock_quantity', []];

        return Product::query()
            ->withHeldAt($pool)
            ->whereNull('products.archived_at')
            ->when($this->search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('generic_name', 'like', "%{$this->search}%")))
            ->when($this->category !== '', fn ($q) => $q->where('type', $this->category))
            ->when($this->level === StockLevel::Out, fn ($q) => $q->whereRaw("{$held} <= 0", $bindings))
            ->when($this->level === StockLevel::Low, fn ($q) => $q->whereRaw("{$held} > 0", $bindings)->whereRaw("{$held} <= ?", [...$bindings, Product::LOW_STOCK_THRESHOLD]));
    }

    /**
     * @return list<array{id: int, name: string, category: string, quantity: string, cost: float, selling: float, level: StockLevel}> by category, then name
     */
    public function rows(): array
    {
        if ($this->rowsCache !== null) {
            return $this->rowsCache;
        }

        $products = $this->query()->orderBy('name')->get();
        $values = StockValuation::parts($products, $this->pool());

        $rows = $products->map(fn (Product $product) => [
            'id' => $product->id,
            'name' => $product->name,
            'category' => $product->typeLabel(),
            'quantity' => $product->stockLabel(),
            'cost' => round($values[$product->id]['batchCost'] + $values[$product->id]['uncoveredCost'], 2),
            'selling' => round($values[$product->id]['batchSelling'] + $values[$product->id]['uncoveredSelling'], 2),
            'level' => StockLevel::of($product),
        ])->sortBy([['category', 'asc'], ['name', 'asc']])->values()->all();

        return $this->rowsCache = $rows;
    }

    /** @return list<array{category: string, products: int, cost: float, selling: float}> */
    public function categoryTotals(): array
    {
        return collect($this->rows())->groupBy('category')->map(fn ($rows, $category) => [
            'category' => $category,
            'products' => $rows->count(),
            'cost' => round((float) $rows->sum('cost'), 2),
            'selling' => round((float) $rows->sum('selling'), 2),
        ])->values()->all();
    }

    /** @return array{products: int, cost: float, selling: float, low: int, out: int} */
    public function totals(): array
    {
        $rows = collect($this->rows());

        return [
            'products' => $rows->count(),
            'cost' => round((float) $rows->sum('cost'), 2),
            'selling' => round((float) $rows->sum('selling'), 2),
            'low' => $rows->filter(fn (array $row) => $row['level'] === StockLevel::Low)->count(),
            'out' => $rows->filter(fn (array $row) => $row['level'] === StockLevel::Out)->count(),
        ];
    }

    public function filtersSummary(): string
    {
        $parts = [];

        if ($this->search !== '') {
            $parts[] = 'Search: "'.$this->search.'"';
        }

        if ($this->category !== '') {
            $parts[] = 'Category: '.(MainCategory::where('slug', $this->category)->value('name') ?? $this->category);
        }

        if ($this->level !== null) {
            $parts[] = $this->level->label();
        }

        if (($pool = $this->pool()) !== null) {
            $parts[] = 'Branch: '.\App\Models\Branch::withoutGlobalScopes()->whereKey($pool)->value('name');
        }

        return $parts ? implode('; ', $parts).'; as of today' : 'All products, as of today';
    }

    public function tableHeaders(): array
    {
        return ['Product', 'Category', 'In Stock', 'Value at Cost', 'Value at Selling Price', 'Status'];
    }

    public function tableRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['name']),
            TableExportService::sanitizeCell($row['category']),
            $row['quantity'],
            $forExcel ? $row['cost'] : 'Rs '.number_format($row['cost'], 2),
            $forExcel ? $row['selling'] : 'Rs '.number_format($row['selling'], 2),
            $row['level']->label(),
        ], $this->rows());
    }

    public function columnTypes(): array
    {
        return ['string', 'string', 'string', 'currency', 'currency', 'string'];
    }

    public function categoryHeaders(): array
    {
        return ['Category', 'Products', 'Value at Cost', 'Value at Selling Price'];
    }

    public function categoryRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['category']),
            $forExcel ? $row['products'] : (string) $row['products'],
            $forExcel ? $row['cost'] : 'Rs '.number_format($row['cost'], 2),
            $forExcel ? $row['selling'] : 'Rs '.number_format($row['selling'], 2),
        ], $this->categoryTotals());
    }

    public function categoryColumnTypes(): array
    {
        return ['string', 'integer', 'currency', 'currency'];
    }
}
