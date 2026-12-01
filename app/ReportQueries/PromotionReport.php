<?php

namespace App\ReportQueries;

use App\Models\SaleItem;
use App\Services\TableExportService;
use Carbon\Carbon;

/**
 * What each promotion did in a period: the sale lines it applied to, what
 * those lines sold for and what the promotion took off them. Read from the
 * promotion name and discount frozen on each sale line, so a promotion that
 * was later changed or ended still reports what it really gave.
 */
class PromotionReport
{
    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /** @return list<array{name: string, invoices: int, lines: int, sales: float, discount: float}> biggest discount first */
    public function rows(): array
    {
        // Through whereHas, so Sale's own scopes (not cancelled, the branch switcher) apply.
        return SaleItem::query()
            ->whereNotNull('sale_items.promotion_name')
            ->whereHas('sale', fn ($q) => $q
                ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
                ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to)))
            ->selectRaw('sale_items.promotion_name as name, COUNT(DISTINCT sale_items.sale_id) as invoices, COUNT(*) as line_count, SUM(sale_items.line_total) as sales, SUM(sale_items.promotion_discount) as discount')
            ->groupBy('sale_items.promotion_name')
            ->orderByDesc('discount')
            ->orderBy('name')
            ->toBase()
            ->get()
            ->map(fn ($row) => [
                'name' => (string) $row->name,
                'invoices' => (int) $row->invoices,
                'lines' => (int) $row->line_count,
                'sales' => round((float) $row->sales, 2),
                'discount' => round((float) $row->discount, 2),
            ])
            ->all();
    }

    /** @return array{invoices: int, sales: float, discount: float} */
    public function totals(): array
    {
        $rows = collect($this->rows());

        return ['invoices' => (int) $rows->sum('invoices'), 'sales' => round((float) $rows->sum('sales'), 2), 'discount' => round((float) $rows->sum('discount'), 2)];
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Date range: {$from} – {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Promotion', 'Invoices', 'Lines', 'Sales', 'Discount Given'];
    }

    public function tableRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => $forExcel
            ? [TableExportService::sanitizeCell($row['name']), $row['invoices'], $row['lines'], $row['sales'], $row['discount']]
            : [TableExportService::sanitizeCell($row['name']), (string) $row['invoices'], (string) $row['lines'], 'Rs '.number_format($row['sales'], 2), 'Rs '.number_format($row['discount'], 2)],
            $this->rows());
    }

    public function columnTypes(): array
    {
        return ['string', 'integer', 'integer', 'currency', 'currency'];
    }
}
