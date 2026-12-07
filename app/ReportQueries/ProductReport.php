<?php

namespace App\ReportQueries;

use App\Enums\QuantityUnit;
use App\Models\MainCategory;
use App\Models\Product;
use App\Services\TableExportService;
use App\Support\Quantity;
use App\Support\StockValuation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ProductReport implements ScreenReport
{
    /** @var array{selling: float, cost: float}|null */
    protected ?array $valuationCache = null;

    protected ?bool $showsUnitsCache = null;

    public function __construct(
        protected string $search = '',
        protected string $typeFilter = '',
    ) {}

    protected function barcodesEnabled(): bool
    {
        return (bool) Auth::user()?->canUseBarcodes();
    }

    public function query(): Builder
    {
        return Product::query()
            ->when($this->search, fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('generic_name', 'like', "%{$this->search}%")
                ->when($this->barcodesEnabled(), fn ($inner) => $inner->orWhere('barcode', 'like', "%{$this->search}%"))))
            ->when($this->typeFilter, fn ($query) => $query->where('type', $this->typeFilter));
    }

    /** Round B: the branch whose stock the figures are, or null for the shop's (BranchStock::viewingPool()). */
    public function pool(): ?int
    {
        $shopId = Auth::user()?->shop_id;

        return $shopId ? \App\Support\BranchStock::viewingPool((int) $shopId) : null;
    }

    public function totalProducts(): int
    {
        return $this->query()->count();
    }

    /**
     * The shop's stock valued product by product, batch by batch
     * (StockValuation, the same figures as the Stock in Hand report's rows),
     * added up in the same order as before so the totals don't move.
     *
     * @return array{selling: float, cost: float}
     */
    protected function batchAwareValuation(): array
    {
        if ($this->valuationCache !== null) {
            return $this->valuationCache;
        }

        $sellingTotal = 0.0;
        $costTotal = 0.0;

        foreach (StockValuation::parts($this->query()->get(), $this->pool()) as $parts) {
            $sellingTotal += $parts['batchSelling'];
            $costTotal += $parts['batchCost'];
            $sellingTotal += $parts['uncoveredSelling'];
            $costTotal += $parts['uncoveredCost'];
        }

        return $this->valuationCache = ['selling' => $sellingTotal, 'cost' => $costTotal];
    }

    /** Current stock valued at selling price — what the shop's on-hand inventory would bring in if sold at list price. */
    public function totalStockValue(): float
    {
        return $this->batchAwareValuation()['selling'];
    }

    /** Current stock valued at cost price — what the shop has tied up in on-hand inventory. */
    public function totalCostValue(): float
    {
        return $this->batchAwareValuation()['cost'];
    }

    public function filtersSummary(): string
    {
        $parts = [];

        if ($this->search) {
            $parts[] = 'Search: "'.$this->search.'"';
        }

        if ($this->typeFilter) {
            $label = MainCategory::where('slug', $this->typeFilter)->value('name')
                ?? ($this->typeFilter === 'sim' ? 'SIM / eSIM (Legacy)' : $this->typeFilter);
            $parts[] = 'Category: '.$label;
        }

        return $parts ? implode('; ', $parts) : 'All records';
    }

    public function summaryCards(): array
    {
        return [
            ['label' => 'Total Products', 'value' => number_format($this->totalProducts())],
            ['label' => 'Total Stock Value', 'value' => 'Rs '.number_format($this->totalStockValue(), 2), 'sub' => 'At selling price'],
            ['label' => 'Total Cost Value', 'value' => 'Rs '.number_format($this->totalCostValue(), 2), 'sub' => 'At cost price'],
        ];
    }

    /** A Unit column only appears once there's something other than pieces to explain. */
    protected function showsUnits(): bool
    {
        return $this->showsUnitsCache ??= $this->query()->where('unit', '!=', QuantityUnit::Piece->value)->exists();
    }

    public function tableHeaders(): array
    {
        return collect(['Product', 'Category', 'Details', ...($this->barcodesEnabled() ? ['Barcode'] : []), 'Price', 'Cost Price', 'Stock', ...($this->showsUnits() ? ['Unit'] : [])])->all();
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->query()->withHeldAt($this->pool())->latest()->get()->map(function (Product $product) use ($forExcel) {
            $name = TableExportService::sanitizeCell($product->name);
            $category = TableExportService::sanitizeCell($product->typeLabel());
            $details = TableExportService::sanitizeCell($product->summaryLine());
            $barcode = TableExportService::sanitizeCell((string) ($product->barcode ?? ''));

            $barcodeCell = $this->barcodesEnabled() ? [$forExcel ? $barcode : ($barcode ?: '—')] : [];
            $unitCell = $this->showsUnits() ? [$product->unit->symbol()] : [];

            return $forExcel
                ? [$name, $category, $details, ...$barcodeCell, (float) $product->price, $product->cost_price !== null ? (float) $product->cost_price : null, $product->stockHere(), ...$unitCell]
                : [$name, $category, $details ?: '—', ...$barcodeCell, 'Rs '.number_format($product->price, 2), $product->cost_price !== null ? 'Rs '.number_format($product->cost_price, 2) : '—', Quantity::plain($product->stockHere()), ...$unitCell];
        })->all();
    }

    public function columnTypes(): array
    {
        return collect(['string', 'string', 'string', ...($this->barcodesEnabled() ? ['string'] : []), 'currency', 'currency', 'quantity', ...($this->showsUnits() ? ['string'] : [])])->all();
    }
}
