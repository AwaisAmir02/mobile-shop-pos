<?php

namespace App\ReportQueries;

use App\Actions\TaxInvoices;
use App\Exports\TableExport;
use App\Models\Sale;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The sales tax register: every sales tax invoice in a period, one row per
 * line, with what a return's sales annex asks for (the buyer's NTN or CNIC
 * and province, the HS code, the rate, the value excluding tax and the tax),
 * in tax invoice number order so a missing number shows. A cancelled
 * invoice keeps its row, marked, and is left out of the totals.
 *
 * It is the shop's own record to file from; nothing is sent anywhere.
 */
class SalesTaxRegister
{
    /** @var Collection<int, array<string, mixed>>|null */
    protected ?Collection $rowsCache = null;

    public function __construct(protected string $from = '', protected string $to = '') {}

    /** @return Collection<int, array<string, mixed>> */
    public function rows(): Collection
    {
        return $this->rowsCache ??= Sale::query()->withoutGlobalScope(ExcludesCancelledSalesScope::class)
            ->whereNotNull('tax_invoice_no')
            ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to))
            ->with('items.product:id,hs_code', 'customer:id,name,business_name,ntn,strn,cnic,province')
            ->orderBy('tax_invoice_no')->get()
            ->flatMap(fn (Sale $sale) => TaxInvoices::lines($sale)->map(fn (array $line) => [
                'sale' => $sale,
                'item' => $line['item'],
                'taxable_value' => $line['taxable_value'],
                'tax_amount' => $line['tax_amount'],
            ]))->values();
    }

    /** @return array{invoices: int, value: float, tax: float, cancelled: int} */
    public function totals(): array
    {
        $active = $this->rows()->reject(fn (array $row) => $row['sale']->isCancelled());

        return [
            'invoices' => $active->pluck('sale.id')->unique()->count(),
            'value' => round((float) $active->sum('taxable_value'), 2),
            'tax' => round((float) $active->sum('tax_amount'), 2),
            'cancelled' => $this->rows()->filter(fn (array $row) => $row['sale']->isCancelled())->pluck('sale.id')->unique()->count(),
        ];
    }

    /** The buyer's tax number for the annex: NTN, else CNIC; blank for a walk-in (an unregistered buyer). */
    public static function buyerNumber(Sale $sale): ?string
    {
        return $sale->customer?->ntn ?: ($sale->customer?->cnic ?: null);
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Date range: {$from} - {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Tax invoice', 'Invoice', 'Date', 'Buyer', 'Buyer NTN / CNIC', 'Buyer STRN', 'Buyer province', 'HS code', 'Description', 'Quantity',
            'Rate %', 'Value excl. tax', 'Sales tax', 'Status'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->rows()->map(function (array $row) use ($forExcel) {
            $sale = $row['sale'];
            $blank = $forExcel ? '' : '-';

            return [
                TaxInvoices::number($sale),
                $sale->invoiceNumber(),
                $forExcel ? TableExport::excelDate($sale->created_at) : $sale->created_at->format('d M Y'),
                TableExportService::sanitizeCell($sale->customer ? ($sale->customer->business_name ?: $sale->customer->name) : 'Walk-in'),
                TableExportService::sanitizeCell(self::buyerNumber($sale) ?? $blank),
                TableExportService::sanitizeCell($sale->customer?->strn ?: $blank),
                $sale->customer?->province?->label() ?? $blank,
                $row['item']->product?->hs_code ?? $blank,
                TableExportService::sanitizeCell($row['item']->product_name),
                Quantity::plain($row['item']->quantity),
                $sale->tax_rate !== null ? (float) $sale->tax_rate : $blank,
                $forExcel ? $row['taxable_value'] : 'Rs '.number_format($row['taxable_value'], 2),
                $forExcel ? $row['tax_amount'] : 'Rs '.number_format($row['tax_amount'], 2),
                $sale->isCancelled() ? 'Cancelled' : 'Issued',
            ];
        })->all();
    }

    public function columnTypes(): array
    {
        return ['string', 'string', 'date', 'string', 'string', 'string', 'string', 'string', 'string', 'string', 'string', 'currency', 'currency', 'string'];
    }
}
