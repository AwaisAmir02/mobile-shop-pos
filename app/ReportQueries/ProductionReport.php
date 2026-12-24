<?php

namespace App\ReportQueries;

use App\Enums\RecordStatus;
use App\Models\ProductionRun;
use App\Models\StockIn;
use App\Models\StockWriteOffItem;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Production yield: what was made in a period, product by product, what it
 * cost (the ingredients or materials taken, plus a factory's labour and
 * overhead), what the recipes wanted but stock didn't hold (the shortfall,
 * as on Food Reports), and where the batches went since: still on the shelf,
 * written off (wastage, staff meals...), or sold and used. "Made" counts
 * what went into stock: a factory's rejects are left out (their cost is
 * carried by the good units; Production Costs shows them).
 */
class ProductionReport
{
    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /** @return Collection<int, ProductionRun> */
    protected function runs(): Collection
    {
        return ProductionRun::query()
            ->with('product')
            ->where('status', RecordStatus::Active->value)
            ->when($this->from, fn ($q) => $q->whereDate('made_on', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('made_on', '<=', $this->to))
            ->get();
    }

    /**
     * @return list<array{name: string, unit: \App\Enums\QuantityUnit, runs: int, made: float, cost: float, shortfall: float, unitCost: ?float, onShelf: float, writtenOff: float, sold: float}> most made first
     */
    public function rows(): array
    {
        $runs = $this->runs();
        $batches = StockIn::query()->whereIn('production_run_id', $runs->pluck('id'))->where('is_byproduct', false)->get(['id', 'production_run_id', 'quantity_remaining']);
        $writtenOff = StockWriteOffItem::query()
            ->whereIn('stock_in_id', $batches->pluck('id'))
            ->whereHas('writeOff')
            ->get(['stock_in_id', 'quantity'])
            ->groupBy('stock_in_id')
            ->map(fn (Collection $items) => Quantity::sum($items->pluck('quantity')));

        return $runs->groupBy('product_id')->map(function (Collection $productRuns) use ($batches, $writtenOff) {
            /** @var ProductionRun $first */
            $first = $productRuns->first();
            $productBatches = $batches->whereIn('production_run_id', $productRuns->pluck('id'));
            $made = Quantity::sum($productRuns->map(fn (ProductionRun $run) => Quantity::subtract($run->quantity, $run->rejected_quantity ?? 0)));
            $onShelf = Quantity::sum($productBatches->pluck('quantity_remaining'));
            $off = Quantity::sum($productBatches->map(fn (StockIn $batch) => $writtenOff[$batch->id] ?? 0));
            // By-products' value came off what the main product carries.
            $cost = round((float) $productRuns->sum('total_cost') + (float) $productRuns->sum('conversion_cost') - (float) $productRuns->sum('byproduct_value'), 2);

            return [
                'name' => $first->product?->name ?? 'Deleted product',
                'unit' => $first->product?->unit ?? \App\Enums\QuantityUnit::Piece,
                'runs' => $productRuns->count(),
                'made' => $made,
                'cost' => $cost,
                'shortfall' => round((float) $productRuns->sum('shortfall_cost'), 2),
                'unitCost' => $made > 0 ? round($cost / $made, 2) : null,
                'onShelf' => $onShelf,
                'writtenOff' => $off,
                'sold' => max(0, Quantity::subtract(Quantity::subtract($made, $onShelf), $off)),
            ];
        })->sortBy([['made', 'desc'], ['name', 'asc']])->values()->all();
    }

    /** @return array{runs: int, cost: float, shortfall: float} */
    public function totals(): array
    {
        $rows = collect($this->rows());

        return ['runs' => (int) $rows->sum('runs'), 'cost' => round((float) $rows->sum('cost'), 2), 'shortfall' => round((float) $rows->sum('shortfall'), 2)];
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Made: {$from} – {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Product', 'Runs', 'Made', 'Cost', 'Cost Each', 'Shortfall', 'Sold or Used', 'Written Off', 'On the Shelf'];
    }

    public function tableRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['name']),
            $forExcel ? $row['runs'] : (string) $row['runs'],
            $row['unit']->amount($row['made']),
            $forExcel ? $row['cost'] : 'Rs '.number_format($row['cost'], 2),
            $row['unitCost'] === null ? ($forExcel ? null : '—') : ($forExcel ? $row['unitCost'] : 'Rs '.number_format($row['unitCost'], 2)),
            $forExcel ? $row['shortfall'] : 'Rs '.number_format($row['shortfall'], 2),
            $row['unit']->amount($row['sold']),
            $row['unit']->amount($row['writtenOff']),
            $row['unit']->amount($row['onShelf']),
        ], $this->rows());
    }

    public function columnTypes(): array
    {
        return ['string', 'integer', 'string', 'currency', 'currency', 'currency', 'string', 'string', 'string'];
    }
}
