<?php

namespace App\ReportQueries;

use App\Enums\SaleSource;
use App\Exports\TableExport;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\Services\TableExportService;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sales History and the Sales report. A school's fee vouchers are Sales
 * underneath but are listed and totalled on Fee Vouchers instead
 * (FeeVoucherRegister), so a month's fees don't bury the counter sales here.
 * Other shops have none, so nothing changes for them.
 */
class SalesReport implements ScreenReport
{
    public function __construct(
        protected string $from = '',
        protected string $to = '',
        protected bool $includeCancelled = false,
    ) {}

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
            ->with('customer')
            ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to));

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
            ->whereHas('sale', fn ($query) => $query
                ->where('source', '!=', SaleSource::FeeVoucher->value)
                ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
                ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to)))
            ->sum('discount_amount');

        return $invoiceDiscount + $itemDiscount;
    }

    /** Goods taken back in the date range, counted on the day they came back. */
    public function totalReturns(): float
    {
        return (float) \App\Models\SaleReturn::query()
            ->when($this->from, fn ($q) => $q->where('return_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->where('return_date', '<=', $this->to))
            ->sum('value_total');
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

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? \Carbon\Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? \Carbon\Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Date range: {$from} – {$to}";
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
            ['label' => 'Total Outstanding', 'value' => 'Rs '.number_format($this->totalOutstanding(), 2), 'sub' => 'Across all customers who currently owe money'],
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
}
