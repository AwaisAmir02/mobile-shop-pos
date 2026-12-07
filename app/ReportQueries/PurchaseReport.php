<?php

namespace App\ReportQueries;

use App\Enums\PurchaseGrouping;
use App\Enums\RecordStatus;
use App\Exports\TableExport;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\StockIn;
use App\Models\Vendor;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Purchase Report: what was bought in a period, by vendor, by product or
 * by receipt, with what was paid for it and what is still owed on it.
 *
 * Every figure is for the period's own stock-in lines, not all time: Owed is
 * what those lines still owe today, Paid is the rest of their cost. Goods made
 * in-house (production runs) are moved from ingredients, not bought, and stock
 * found on Adjust stock was never bought either, so both are left out. A
 * receipt is the lines saved together on one Stock In or one goods receipt
 * (stock_ins.receipt_id); older lines, saved before receipts were kept, stand
 * as a receipt of their own.
 */
class PurchaseReport
{
    /** @var Collection<int, StockIn>|null */
    protected ?Collection $linesCache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
        protected string $vendorId = '',
        protected string $productId = '',
    ) {}

    public function query(): Builder
    {
        return StockIn::query()
            ->inCurrentBranch()
            ->whereNull('stock_ins.production_run_id')
            ->whereNull('stock_ins.adjustment_reason')
            ->whereNull('stock_ins.origin')
            ->when($this->from, fn ($q) => $q->whereDate('stock_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('stock_date', '<=', $this->to))
            ->when($this->vendorId !== '', fn ($q) => $q->where('vendor_id', $this->vendorId))
            ->when($this->productId !== '', fn ($q) => $q->where('product_id', $this->productId));
    }

    /** @return Collection<int, StockIn> */
    protected function lines(): Collection
    {
        return $this->linesCache ??= $this->query()->with('vendor')->latest('stock_date')->latest('id')->get();
    }

    /**
     * @return array{purchases: float, paid: float, owed: float, lines: int, receipts: int, noCostLines: int, returns: float, net: float}
     */
    public function totals(): array
    {
        $lines = $this->lines();
        $purchases = round((float) $lines->sum(fn (StockIn $line) => (float) ($line->total_cost ?? 0)), 2);
        $owed = round((float) $lines->sum(fn (StockIn $line) => $line->amountOwed()), 2);
        $returns = $this->returnsTotal();

        return [
            'purchases' => $purchases,
            'paid' => round($purchases - $owed, 2),
            'owed' => $owed,
            'lines' => $lines->count(),
            'receipts' => $lines->map(fn (StockIn $line) => $line->receiptKey())->unique()->count(),
            'noCostLines' => $lines->filter(fn (StockIn $line) => $line->total_cost === null)->count(),
            'returns' => $returns,
            'net' => round($purchases - $returns, 2),
        ];
    }

    /** Goods sent back to vendors in the same period (debit notes), for the same vendor and product when those are picked. */
    public function returnsTotal(): float
    {
        $query = PurchaseReturn::query()
            ->where('purchase_returns.status', RecordStatus::Active->value)
            ->when($this->from, fn ($q) => $q->whereDate('return_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('return_date', '<=', $this->to))
            ->when($this->vendorId !== '', fn ($q) => $q->where('vendor_id', $this->vendorId));

        if ($this->productId === '') {
            return round((float) $query->sum('total_value'), 2);
        }

        return round((float) \App\Models\PurchaseReturnItem::query()
            ->whereIn('purchase_return_id', $query->select('purchase_returns.id'))
            ->where('product_id', $this->productId)
            ->sum('line_value'), 2);
    }

    /**
     * One row per vendor, product or receipt, biggest first (receipts newest first).
     *
     * @return list<array{key: string, label: string, sub: ?string, date: ?string, lines: int, quantity: ?string, purchases: float, paid: float, owed: float}>
     */
    public function grouped(PurchaseGrouping $by = PurchaseGrouping::Vendor): array
    {
        $groups = $this->lines()->groupBy(fn (StockIn $line) => match ($by) {
            PurchaseGrouping::Product => 'p'.($line->product_id ?? ('name:'.$line->product_name)),
            PurchaseGrouping::Receipt => 'r'.$line->receiptKey(),
            default => 'v'.($line->vendor_id ?? 0),
        });

        $rows = $groups->map(function (Collection $lines, string $key) use ($by) {
            /** @var StockIn $first */
            $first = $lines->first();
            $purchases = round((float) $lines->sum(fn (StockIn $line) => (float) ($line->total_cost ?? 0)), 2);
            $owed = round((float) $lines->sum(fn (StockIn $line) => $line->amountOwed()), 2);

            return [
                'key' => $key,
                'label' => match ($by) {
                    PurchaseGrouping::Product => $first->product_name,
                    PurchaseGrouping::Receipt => $first->receiptNumber(),
                    default => $first->vendor?->name ?? 'No vendor',
                },
                'sub' => $by === PurchaseGrouping::Receipt ? ($first->vendor?->name ?? 'No vendor') : null,
                'date' => $by === PurchaseGrouping::Receipt ? $first->stock_date->toDateString() : null,
                'lines' => $lines->count(),
                // One unit per product, so only a product row can add its quantities up.
                'quantity' => $by === PurchaseGrouping::Product ? $first->unit->groupedAmount(Quantity::sum($lines->pluck('quantity'))) : null,
                'purchases' => $purchases,
                'paid' => round($purchases - $owed, 2),
                'owed' => $owed,
            ];
        })->values()->all();

        usort($rows, fn (array $a, array $b) => $by === PurchaseGrouping::Receipt
            ? [$b['date'], $b['key']] <=> [$a['date'], $a['key']]
            : [$b['purchases'], $a['label']] <=> [$a['purchases'], $b['label']]);

        return $rows;
    }

    public function filtersSummary(PurchaseGrouping $by = PurchaseGrouping::Vendor): string
    {
        $parts = [];

        if ($this->from || $this->to) {
            $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
            $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';
            $parts[] = "Date range: {$from} – {$to}";
        }

        if ($this->vendorId !== '') {
            $parts[] = 'Vendor: '.(Vendor::find($this->vendorId)?->name ?? 'Unknown');
        }

        if ($this->productId !== '') {
            $parts[] = 'Product: '.(Product::find($this->productId)?->name ?? 'Unknown');
        }

        $parts[] = 'By '.strtolower($by->label());

        return implode('; ', $parts);
    }

    public function groupHeaders(PurchaseGrouping $by): array
    {
        return match ($by) {
            PurchaseGrouping::Product => ['Product', 'Lines', 'Quantity', 'Purchases', 'Paid', 'Owed'],
            PurchaseGrouping::Receipt => ['Receipt', 'Date', 'Vendor', 'Lines', 'Purchases', 'Paid', 'Owed'],
            default => ['Vendor', 'Lines', 'Purchases', 'Paid', 'Owed'],
        };
    }

    public function groupRows(PurchaseGrouping $by, bool $forExcel): array
    {
        return array_map(function (array $row) use ($by, $forExcel) {
            $label = TableExportService::sanitizeCell($row['label']);
            $money = $forExcel ? [$row['purchases'], $row['paid'], $row['owed']] : array_map(fn ($v) => 'Rs '.number_format($v, 2), [$row['purchases'], $row['paid'], $row['owed']]);

            return match ($by) {
                PurchaseGrouping::Product => [$label, $forExcel ? $row['lines'] : (string) $row['lines'], $row['quantity'], ...$money],
                PurchaseGrouping::Receipt => [$label, $forExcel ? TableExport::excelDate(Carbon::parse($row['date'])) : Carbon::parse($row['date'])->format('d M Y'), TableExportService::sanitizeCell((string) $row['sub']), $forExcel ? $row['lines'] : (string) $row['lines'], ...$money],
                default => [$label, $forExcel ? $row['lines'] : (string) $row['lines'], ...$money],
            };
        }, $this->grouped($by));
    }

    public function groupColumnTypes(PurchaseGrouping $by): array
    {
        return match ($by) {
            PurchaseGrouping::Product => ['string', 'integer', 'string', 'currency', 'currency', 'currency'],
            PurchaseGrouping::Receipt => ['string', 'date', 'string', 'integer', 'currency', 'currency', 'currency'],
            default => ['string', 'integer', 'currency', 'currency', 'currency'],
        };
    }
}
