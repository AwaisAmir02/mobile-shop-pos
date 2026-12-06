<?php

namespace App\ReportQueries;

use App\Enums\StockMovementKind;
use App\Exports\TableExport;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\StockWriteOff;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Stock Movements: every change to stock in a period, newest first, with what
 * moved it, the batch, the cost and who entered it, from stock_movements.
 *
 * Dates are business dates (moved_on), so a backdated sale shows on its own
 * day. For one product, the stock at the start and end of the period is the
 * sum of its movements up to then; before the shop's stock_tracked_from it
 * isn't known, and the report says "Not available" instead of guessing.
 * Balance After is what the product held right after the row was entered.
 */
class StockMovementReport
{
    /** @var Collection<int, StockMovement>|null */
    protected ?Collection $cache = null;

    public function __construct(
        protected Shop $shop,
        protected string $productId = '',
        protected string $from = '',
        protected string $to = '',
        protected ?StockMovementKind $kind = null,
    ) {}

    public function query(): Builder
    {
        return StockMovement::query()
            ->when($this->productId !== '', fn ($q) => $q->where('product_id', $this->productId))
            ->when($this->from, fn ($q) => $q->where('moved_on', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->where('moved_on', '<=', $this->to))
            ->when($this->kind !== null, fn ($q) => $q->where('kind', $this->kind->value));
    }

    /** @return Collection<int, StockMovement> newest first */
    public function movements(): Collection
    {
        return $this->cache ??= $this->query()->with(['product', 'user', 'source', 'stockIn'])->orderByDesc('moved_on')->orderByDesc('id')->get();
    }

    /** The day this shop's stock history starts; stock before it isn't known. */
    public function trackedFrom(): string
    {
        return ($this->shop->stock_tracked_from ?? $this->shop->created_at)->toDateString();
    }

    /** Whether the period starts before the history does. */
    public function startsBeforeTracking(): bool
    {
        return $this->from === '' || $this->from < $this->trackedFrom();
    }

    /**
     * For one product: stock at the start of the period, what the period
     * moved, and stock at its end. Null start (and end) before tracking began.
     *
     * @return array{opening: int|float|null, moved: int|float, closing: int|float|null, in: int|float, out: int|float}|null null without a product
     */
    public function productSummary(): ?array
    {
        if ($this->productId === '') {
            return null;
        }

        $period = StockMovement::query()->where('product_id', $this->productId)
            ->when($this->from, fn ($q) => $q->where('moved_on', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->where('moved_on', '<=', $this->to))
            ->pluck('quantity');

        $in = Quantity::sum($period->filter(fn ($q) => Quantity::compare($q, 0) > 0));
        $out = Quantity::sum($period->filter(fn ($q) => Quantity::compare($q, 0) < 0));
        $moved = Quantity::add($in, $out);

        $opening = $this->startsBeforeTracking()
            ? null
            : Quantity::normalize(StockMovement::query()->where('product_id', $this->productId)->where('moved_on', '<', $this->from)->sum('quantity'));

        return ['opening' => $opening, 'moved' => $moved, 'closing' => $opening === null ? null : Quantity::add($opening, $moved), 'in' => $in, 'out' => $out];
    }

    /** "INV-000123", "SR-000045", "DN-000002": the document behind a row. */
    public static function reference(StockMovement $movement): string
    {
        $source = $movement->source;

        return match (true) {
            $source instanceof Sale => $source->invoiceNumber(),
            $source instanceof SaleReturn => $source->number(),
            $source instanceof PurchaseReturn => $source->number(),
            $source instanceof StockWriteOff => 'WO-'.str_pad((string) $source->id, 6, '0', STR_PAD_LEFT),
            $source instanceof StockIn => $source->receiptNumber(),
            $source instanceof \App\Models\ProductionRun => 'Production #'.$source->id,
            $source instanceof \App\Models\WorkOrder => $source->reference(),
            $source instanceof Product => 'Product',
            default => '—',
        };
    }

    public function filtersSummary(): string
    {
        $parts = [];

        if ($this->productId !== '') {
            $parts[] = 'Product: '.(Product::find($this->productId)?->name ?? 'Unknown');
        }

        if ($this->from || $this->to) {
            $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
            $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';
            $parts[] = "Date range: {$from} – {$to}";
        }

        if ($this->kind !== null) {
            $parts[] = 'Kind: '.$this->kind->label();
        }

        $parts[] = 'Tracked since '.Carbon::parse($this->trackedFrom())->format('d M Y');

        return implode('; ', $parts);
    }

    public function tableHeaders(): array
    {
        return ['Date', 'Product', 'Kind', 'Quantity', 'Balance After', 'Reference', 'Batch', 'Cost', 'Entered By', 'Note'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->movements()->map(fn (StockMovement $row) => [
            $forExcel ? TableExport::excelDate($row->moved_on) : $row->moved_on->format('d M Y'),
            TableExportService::sanitizeCell($row->product?->name ?? 'Deleted product'),
            $row->kind->label(),
            $forExcel ? $row->quantity : (Quantity::compare($row->quantity, 0) > 0 ? '+' : '').Quantity::plain($row->quantity),
            $forExcel ? $row->balance_after : Quantity::plain($row->balance_after),
            self::reference($row),
            $row->stockIn !== null ? 'Received '.$row->stockIn->stock_date->format('d M Y') : ($forExcel ? '' : '—'),
            $row->cost_price !== null ? ($forExcel ? (float) $row->cost_price : 'Rs '.number_format($row->cost_price, 2)) : ($forExcel ? null : '—'),
            TableExportService::sanitizeCell($row->user?->name ?? '—'),
            TableExportService::sanitizeCell($row->note ?? ($forExcel ? '' : '—')),
        ])->all();
    }

    public function columnTypes(): array
    {
        return ['date', 'string', 'string', 'quantity', 'quantity', 'string', 'string', 'currency', 'string', 'string'];
    }
}
