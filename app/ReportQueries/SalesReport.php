<?php

namespace App\ReportQueries;

use App\Enums\ReportPeriod;
use App\Enums\SalePaymentMethod;
use App\Enums\SaleSource;
use App\Exports\TableExport;
use App\Models\Customer;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\Models\User;
use App\Services\TableExportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sales History, the Sales screen report, and the Sales Report (by customer,
 * cashier, payment method, category or product, with day or month subtotals).
 * A school's fee vouchers are Sales underneath but are listed and totalled on
 * Fee Vouchers instead (FeeVoucherRegister), so a month's fees don't bury the
 * counter sales here. Other shops have none, so nothing changes for them.
 *
 * Filters pick whole invoices: a category or product filter keeps the invoices
 * that have such a line, and itemTotals() says what those lines alone came to.
 */
class SalesReport implements ScreenReport
{
    /** @var Collection<int, Sale>|null */
    protected ?Collection $salesCache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
        protected bool $includeCancelled = false,
        protected string $customerId = '',
        protected string $userId = '',
        protected string $paymentMethod = '',
        protected string $category = '',
        protected string $productId = '',
    ) {}

    /** Whether anything narrows the sales beyond "all of them". */
    public function isFiltered(): bool
    {
        return $this->from !== '' || $this->to !== '' || $this->hasSaleFilters();
    }

    /** The filters other than the date range. */
    protected function hasSaleFilters(): bool
    {
        return $this->customerId !== '' || $this->userId !== '' || $this->paymentMethod !== '' || $this->hasItemFilters();
    }

    protected function hasItemFilters(): bool
    {
        return $this->category !== '' || $this->productId !== '';
    }

    /** The customer, cashier, payment method, category and product filters, on a sales query. */
    protected function applySaleFilters(Builder $query): Builder
    {
        return $query
            ->when($this->customerId !== '', fn ($q) => $q->where('sales.customer_id', $this->customerId))
            ->when($this->userId !== '', fn ($q) => $q->where('sales.user_id', $this->userId))
            ->when($this->paymentMethod !== '', fn ($q) => $q->whereHas('payments', fn ($p) => $p->where('payment_method', $this->paymentMethod)))
            ->when($this->hasItemFilters(), fn ($q) => $q->whereHas('items', fn ($items) => $this->applyItemFilters($items)));
    }

    protected function applyItemFilters(Builder $query): Builder
    {
        return $query
            ->when($this->category !== '', fn ($q) => $q->where('product_type', $this->category))
            ->when($this->productId !== '', fn ($q) => $q->where('product_id', $this->productId));
    }

    protected function applyDates(Builder $query, string $column = 'created_at'): Builder
    {
        return $query
            ->when($this->from, fn ($q) => $q->whereDate($column, '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate($column, '<=', $this->to));
    }

    /**
     * Summary totals (totalRevenue/totalDiscount/totalOutstanding) always
     * go through this with $excludeCancelled left true, regardless of
     * $includeCancelled — a cancelled sale never contributes to a total
     * even on the one screen (Sales History) that lists it on screen.
     */
    protected function baseQuery(bool $excludeCancelled): Builder
    {
        $query = Sale::query()
            ->where('sales.source', '!=', SaleSource::FeeVoucher->value)
            ->withCount('items')
            ->withSum('payments', 'amount')->withSum('returns', 'due_reduction')->withCount('returns')
            ->with('customer');

        $this->applySaleFilters($this->applyDates($query, 'sales.created_at'));

        if (! $excludeCancelled) {
            $query->withoutGlobalScope(ExcludesCancelledSalesScope::class);
        }

        return $query;
    }

    public function query(): Builder
    {
        return $this->baseQuery(excludeCancelled: ! $this->includeCancelled);
    }

    public function totalRevenue(): float
    {
        return (float) $this->baseQuery(excludeCancelled: true)->sum('total');
    }

    /**
     * Invoice-level plus item-level discounts, scoped to the same date
     * range as everything else on this report — mirrors the formula
     * ShopReportService::summary() uses for its own period-scoped figure,
     * just re-scoped to this screen's own from/to filter instead of the
     * day/month period selector.
     */
    public function totalDiscount(): float
    {
        $invoiceDiscount = (float) $this->baseQuery(excludeCancelled: true)->sum('discount_amount');

        $itemDiscount = (float) SaleItem::query()
            ->whereHas('sale', fn ($query) => $this->applySaleFilters($this->applyDates($query
                ->where('source', '!=', SaleSource::FeeVoucher->value))))
            ->sum('discount_amount');

        return $invoiceDiscount + $itemDiscount;
    }

    /**
     * Goods taken back in the date range, counted on the day they came back.
     * With other filters, only returns against the sales those filters pick.
     */
    public function totalReturns(): float
    {
        return (float) $this->returnsQuery()->sum('value_total');
    }

    protected function returnsQuery(): Builder
    {
        return $this->applyDates(SaleReturn::query(), 'return_date')
            ->when($this->hasSaleFilters(), fn ($q) => $q->whereHas('sale', fn ($sale) => $this->applySaleFilters($sale)));
    }

    /** A running balance, like Udhaar's own Total Outstanding — deliberately not scoped to the from/to filters above. */
    public function totalOutstanding(): float
    {
        return (float) Sale::query()
            ->where('sales.source', '!=', SaleSource::FeeVoucher->value)
            ->owing()
            ->orderBy('sales.id')
            ->get()
            ->sum(fn (Sale $sale) => $sale->amountDue());
    }

    /** What is still owed on the sales this report picks (its dates and filters), today. */
    public function outstandingInRange(): float
    {
        $query = Sale::query()->where('sales.source', '!=', SaleSource::FeeVoucher->value);

        return (float) $this->applySaleFilters($this->applyDates($query, 'sales.created_at'))
            ->owing()
            ->orderBy('sales.id')
            ->get()
            ->sum(fn (Sale $sale) => $sale->amountDue());
    }

    /**
     * What the category or product lines alone came to on the picked invoices.
     *
     * @return array{quantity: float, sales: float}|null null when neither filter is set
     */
    public function itemTotals(): ?array
    {
        if (! $this->hasItemFilters()) {
            return null;
        }

        $row = $this->applyItemFilters(SaleItem::query())
            ->whereHas('sale', fn ($query) => $this->applySaleFilters($this->applyDates($query
                ->where('source', '!=', SaleSource::FeeVoucher->value))))
            ->selectRaw('COALESCE(SUM(quantity), 0) as quantity, COALESCE(SUM(line_total), 0) as sales')
            ->toBase()
            ->first();

        return ['quantity' => (float) $row->quantity, 'sales' => (float) $row->sales];
    }

    /**
     * Day or month subtotals. Returns are counted on the day they came back,
     * like totalReturns(); outstanding is what the period's sales still owe.
     *
     * @return list<array{period: string, label: string, invoices: int, revenue: float, discount: float, returns: float, net: float, outstanding: float}>
     */
    public function subtotals(ReportPeriod $groupBy = ReportPeriod::Day): array
    {
        $key = fn (Carbon $date) => $groupBy->keyFor($date);
        $label = fn (string $period) => $groupBy->labelFor($period);

        $sales = $this->sales();
        $itemDiscounts = SaleItem::query()->whereIn('sale_id', $sales->pluck('id'))
            ->selectRaw('sale_id, SUM(discount_amount) as discount')->groupBy('sale_id')->toBase()->pluck('discount', 'sale_id');

        $rows = [];
        $blank = fn (string $period) => ['period' => $period, 'label' => $label($period), 'invoices' => 0, 'revenue' => 0.0, 'discount' => 0.0, 'returns' => 0.0, 'net' => 0.0, 'outstanding' => 0.0];

        foreach ($sales as $sale) {
            $period = $key($sale->created_at);
            $rows[$period] ??= $blank($period);
            $rows[$period]['invoices']++;
            $rows[$period]['revenue'] += (float) $sale->total;
            $rows[$period]['discount'] += (float) $sale->discount_amount + (float) ($itemDiscounts[$sale->id] ?? 0);
            $rows[$period]['outstanding'] += $sale->amountDue();
        }

        foreach ($this->returnsQuery()->get(['return_date', 'value_total']) as $return) {
            $period = $key($return->return_date);
            $rows[$period] ??= $blank($period);
            $rows[$period]['returns'] += (float) $return->value_total;
        }

        krsort($rows);

        return array_values(array_map(function (array $row) {
            foreach (['revenue', 'discount', 'returns', 'outstanding'] as $money) {
                $row[$money] = round($row[$money], 2);
            }
            $row['net'] = round($row['revenue'] - $row['returns'], 2);

            return $row;
        }, $rows));
    }

    /** @return Collection<int, Sale> the picked, not-cancelled sales, newest first, with their paid and returned sums */
    protected function sales(): Collection
    {
        return $this->salesCache ??= $this->baseQuery(excludeCancelled: true)->with('user')->latest()->get();
    }

    public function filtersSummary(): string
    {
        $parts = [];

        if ($this->from || $this->to) {
            $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
            $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';
            $parts[] = "Date range: {$from} – {$to}";
        }

        if ($this->customerId !== '') {
            $parts[] = 'Customer: '.(Customer::find($this->customerId)?->name ?? 'Unknown');
        }

        if ($this->userId !== '') {
            $parts[] = 'Cashier: '.(User::query()->where('shop_id', auth()->user()?->shop_id)->find($this->userId)?->name ?? 'Unknown');
        }

        if ($this->paymentMethod !== '') {
            $parts[] = 'Paid by: '.(SalePaymentMethod::tryFrom($this->paymentMethod)?->label() ?? $this->paymentMethod);
        }

        if ($this->category !== '') {
            $parts[] = 'Category: '.(MainCategory::where('slug', $this->category)->value('name') ?? $this->category);
        }

        if ($this->productId !== '') {
            $parts[] = 'Product: '.(Product::find($this->productId)?->name ?? 'Unknown');
        }

        return $parts ? implode('; ', $parts) : 'All records';
    }

    public function summaryCards(): array
    {
        $returns = $this->totalReturns();

        return [
            ['label' => 'Total Revenue', 'value' => 'Rs '.number_format($this->totalRevenue(), 2)],
            ...($returns > 0 ? [
                ['label' => 'Returns', 'value' => 'Rs '.number_format($returns, 2), 'sub' => 'Goods taken back in this period'],
                ['label' => 'Net Sales', 'value' => 'Rs '.number_format($this->totalRevenue() - $returns, 2), 'sub' => 'Revenue less returns'],
            ] : []),
            ['label' => 'Total Discount Given', 'value' => 'Rs '.number_format($this->totalDiscount(), 2)],
            $this->isFiltered()
                ? ['label' => 'Total Outstanding', 'value' => 'Rs '.number_format($this->outstandingInRange(), 2), 'sub' => 'Still owed on the sales shown']
                : ['label' => 'Total Outstanding', 'value' => 'Rs '.number_format($this->totalOutstanding(), 2), 'sub' => 'Across all customers who currently owe money'],
        ];
    }

    public function tableHeaders(): array
    {
        return ['Invoice', 'Date', 'Customer', 'Items', 'Total', 'Paid', 'Status'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->query()->latest()->get()->map(function (Sale $sale) use ($forExcel) {
            $customer = TableExportService::sanitizeCell($sale->customer?->name ?? 'Walk-in');
            $status = $sale->isCancelled() ? 'Cancelled' : ucfirst($sale->paymentStatus());

            return $forExcel
                ? [$sale->invoiceNumber(), TableExport::excelDate($sale->created_at), $customer, (int) $sale->items_count, (float) $sale->total, (float) $sale->amountPaid(), $status]
                : [$sale->invoiceNumber(), $sale->created_at->format('d M Y, h:i A'), $customer, (string) $sale->items_count, 'Rs '.number_format($sale->total, 2), 'Rs '.number_format($sale->amountPaid(), 2), $status];
        })->all();
    }

    public function columnTypes(): array
    {
        return ['string', 'date', 'string', 'integer', 'currency', 'currency', 'string'];
    }

    /** The Sales Report's subtotal table, for its export. */
    public function subtotalHeaders(): array
    {
        return ['Period', 'Invoices', 'Revenue', 'Discount', 'Returns', 'Net Sales', 'Outstanding'];
    }

    public function subtotalRows(ReportPeriod $groupBy, bool $forExcel): array
    {
        return array_map(fn (array $row) => $forExcel
            ? [$row['label'], $row['invoices'], $row['revenue'], $row['discount'], $row['returns'], $row['net'], $row['outstanding']]
            : [$row['label'], (string) $row['invoices'], ...array_map(fn ($v) => 'Rs '.number_format($v, 2), [$row['revenue'], $row['discount'], $row['returns'], $row['net'], $row['outstanding']])],
            $this->subtotals($groupBy));
    }

    public function subtotalColumnTypes(): array
    {
        return ['string', 'integer', 'currency', 'currency', 'currency', 'currency', 'currency'];
    }

    /** The Sales Report's invoice list: who sold it and how it was paid, beside the history columns. */
    public function invoiceHeaders(): array
    {
        return ['Invoice', 'Date', 'Customer', 'Cashier', 'Total', 'Discount', 'Paid', 'Due'];
    }

    public function invoiceRows(bool $forExcel): array
    {
        return $this->sales()->map(function (Sale $sale) use ($forExcel) {
            $customer = TableExportService::sanitizeCell($sale->customer?->name ?? 'Walk-in');
            $cashier = TableExportService::sanitizeCell($sale->user?->name ?? '—');
            $money = [(float) $sale->total, (float) $sale->discount_amount, $sale->amountPaid(), $sale->amountDue()];

            return $forExcel
                ? [$sale->invoiceNumber(), TableExport::excelDate($sale->created_at), $customer, $cashier, ...$money]
                : [$sale->invoiceNumber(), $sale->created_at->format('d M Y, h:i A'), $customer, $cashier, ...array_map(fn ($v) => 'Rs '.number_format($v, 2), $money)];
        })->all();
    }

    public function invoiceColumnTypes(): array
    {
        return ['string', 'date', 'string', 'string', 'currency', 'currency', 'currency', 'currency'];
    }
}
