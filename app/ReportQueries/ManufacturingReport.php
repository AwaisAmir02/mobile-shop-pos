<?php

namespace App\ReportQueries;

use App\Enums\QuantityUnit;
use App\Enums\RecordStatus;
use App\Models\FoodIngredientUse;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Support\Quantity;
use Illuminate\Support\Collection;

/**
 * A factory's production in a period (Company group P1), in two tables:
 *
 * - costSheet(): each product made, started, rejected and good, its yield,
 *   what the materials and the conversion cost (labour and overhead) came
 *   to, and the cost of one good unit;
 * - consumption(): each material taken by production runs, how much and
 *   what it cost, from the batches it came out of.
 *
 * Cancelled runs are left out, and so is what they took (their use rows
 * are deleted when the materials go back).
 */
class ManufacturingReport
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
     * @return list<array{name: string, unit: QuantityUnit, runs: int, started: int|float, rejected: int|float, good: int|float, yield: ?float, materials: float, conversion: float, total: float, unitCost: ?float}> most made first
     */
    public function costSheet(): array
    {
        return $this->runs()->groupBy('product_id')->map(function (Collection $runs) {
            /** @var ProductionRun $first */
            $first = $runs->first();
            $started = Quantity::sum($runs->pluck('quantity'));
            $rejected = Quantity::sum($runs->pluck('rejected_quantity'));
            $good = Quantity::subtract($started, $rejected);
            $materials = round((float) $runs->sum('total_cost'), 2);
            // Labour and overhead: the conversion cost in-house, a job worker's charge outside (Company group P2).
            $conversion = round((float) $runs->sum('conversion_cost') + (float) $runs->sum('outside_charge'), 2);
            $total = round($materials + $conversion, 2);

            return [
                'name' => $first->product?->name ?? 'Deleted product',
                'unit' => $first->product?->unit ?? QuantityUnit::Piece,
                'runs' => $runs->count(),
                'started' => $started,
                'rejected' => $rejected,
                'good' => $good,
                'yield' => (float) $started > 0 ? round((float) $good / (float) $started * 100, 1) : null,
                'materials' => $materials,
                'conversion' => $conversion,
                'total' => $total,
                'unitCost' => (float) $good > 0 ? round($total / (float) $good, 2) : null,
            ];
        })->sortBy([['good', 'desc'], ['name', 'asc']])->values()->all();
    }

    /**
     * @return list<array{name: string, unit: QuantityUnit, quantity: int|float, cost: float}> most costly first
     */
    public function consumption(): array
    {
        $runIds = $this->runs()->pluck('id');
        $uses = FoodIngredientUse::query()->whereIn('production_run_id', $runIds)->where('shortfall', false)->get();
        $products = Product::query()->whereIn('id', $uses->pluck('product_id')->unique())->get(['id', 'name', 'unit'])->keyBy('id');

        return $uses->groupBy('product_id')->map(fn (Collection $rows, $productId) => [
            'name' => $products->get($productId)?->name ?? 'Deleted product',
            'unit' => $products->get($productId)?->unit ?? QuantityUnit::Piece,
            'quantity' => Quantity::sum($rows->pluck('quantity')),
            'cost' => round((float) $rows->sum(fn (FoodIngredientUse $use) => $use->value()), 2),
        ])->sortBy([['cost', 'desc'], ['name', 'asc']])->values()->all();
    }

    /**
     * Rejects by why they were rejected (Company group P2); what was rejected without a reason is "Not recorded".
     *
     * @return list<array{reason: string, quantity: int|float, runs: int}> most first
     */
    public function rejectsByReason(): array
    {
        $runs = $this->runs()->filter(fn (ProductionRun $run) => (float) $run->rejected_quantity > 0);
        $lines = \App\Models\ProductionReject::query()->whereIn('production_run_id', $runs->pluck('id'))->get();
        $rows = $lines->groupBy(fn ($line) => $line->reason->label())->map(fn (Collection $group, string $label) => [
            'reason' => $label,
            'quantity' => Quantity::sum($group->pluck('quantity')),
            'runs' => $group->pluck('production_run_id')->unique()->count(),
        ]);

        $unexplained = $runs->map(fn (ProductionRun $run) => Quantity::subtract($run->rejected_quantity, Quantity::sum($lines->where('production_run_id', $run->id)->pluck('quantity'))))
            ->filter(fn ($quantity) => Quantity::compare($quantity, 0) > 0);

        if ($unexplained->isNotEmpty()) {
            $rows->put('Not recorded', ['reason' => 'Not recorded', 'quantity' => Quantity::sum($unexplained->values()->all()), 'runs' => $unexplained->count()]);
        }

        return $rows->sortByDesc(fn (array $row) => (float) $row['quantity'])->values()->all();
    }

    /**
     * Open work orders and the materials they hold now (work in progress), whatever the period.
     *
     * @return list<array{order: \App\Models\WorkOrder, held: float}>
     */
    public function workInProgress(): array
    {
        return \App\Models\WorkOrder::query()->with(['product', 'jobWorker'])
            ->where('status', \App\Enums\WorkOrderStatus::Issued->value)->orderBy('number')->get()
            ->map(fn ($order) => ['order' => $order, 'held' => \App\Actions\WorkOrders::figures($order)['held']])
            ->filter(fn (array $row) => $row['held'] > 0)->values()->all();
    }

    /** @return array{runs: int, materials: float, conversion: float, total: float} */
    public function totals(): array
    {
        $sheet = collect($this->costSheet());

        return [
            'runs' => (int) $sheet->sum('runs'),
            'materials' => round((float) $sheet->sum('materials'), 2),
            'conversion' => round((float) $sheet->sum('conversion'), 2),
            'total' => round((float) $sheet->sum('total'), 2),
        ];
    }
}
