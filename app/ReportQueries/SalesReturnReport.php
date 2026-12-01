<?php

namespace App\ReportQueries;

use App\Enums\RecordStatus;
use App\Exports\TableExport;
use App\Models\Customer;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The Sales Return Report: every return in a period, dated the day the goods
 * came back (as on the Sales report), with how its value was settled (cash or
 * account refund, store credit, an exchange, or taken off what the customer
 * still owed) and whether each item went back on the shelf or was written off.
 *
 * Cancelled returns are listed only when asked for, and never counted in a
 * total.
 */
class SalesReturnReport
{
    /** @var Collection<int, SaleReturn>|null */
    protected ?Collection $returnsCache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
        protected string $customerId = '',
        protected string $refundMethod = '',
        protected bool $cancelledOnly = false,
    ) {}

    public function query(): Builder
    {
        $query = SaleReturn::query()
            ->when($this->from, fn ($q) => $q->where('return_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->where('return_date', '<=', $this->to))
            ->when($this->customerId !== '', fn ($q) => $q->where('customer_id', $this->customerId))
            ->when($this->refundMethod !== '', fn ($q) => $q->where('refund_method', $this->refundMethod));

        // Active only by default (the model's own scope); the cancelled ones on request.
        if ($this->cancelledOnly) {
            $query->withoutGlobalScope(ExcludesCancelledScope::class)->where('sale_returns.status', RecordStatus::Cancelled->value);
        }

        return $query;
    }

    /** @return Collection<int, SaleReturn> newest first, with the sale, customer, person and items */
    public function returns(): Collection
    {
        return $this->returnsCache ??= $this->query()->with(['customer', 'user', 'items', 'sale'])->latest('return_date')->latest('id')->get();
    }

    /**
     * Active returns only.
     *
     * @return array{count: int, value: float, cash: float, credit: float, exchange: float, dueReduction: float, restocked: float, writtenOff: float}
     */
    public function totals(): array
    {
        $active = $this->returns()->reject(fn (SaleReturn $return) => $return->isCancelled());
        $items = $active->flatMap->items;

        return [
            'count' => $active->count(),
            'value' => round((float) $active->sum('value_total'), 2),
            'cash' => round((float) $active->sum('refund_cash'), 2),
            'credit' => round((float) $active->sum('refund_credit'), 2),
            'exchange' => round((float) $active->sum('refund_exchange'), 2),
            'dueReduction' => round((float) $active->sum('due_reduction'), 2),
            'restocked' => round((float) $items->reject(fn (SaleReturnItem $item) => self::writtenOff($item))->sum('value'), 2),
            'writtenOff' => round((float) $items->filter(fn (SaleReturnItem $item) => self::writtenOff($item))->sum('value'), 2),
        ];
    }

    /** A damaged item goes back into its batch and is written off at once (SaleReturns), so the disposition says which. */
    public static function writtenOff(SaleReturnItem $item): bool
    {
        return $item->disposition === SaleReturnItem::DAMAGED;
    }

    /** "Back in stock", "Written off" or "Some written off" for a return's items. */
    public static function itemsOutcome(SaleReturn $return): string
    {
        $restocked = $return->items->reject(fn (SaleReturnItem $item) => self::writtenOff($item))->count();

        return match (true) {
            $restocked === $return->items->count() => 'Back in stock',
            $restocked === 0 => 'Written off',
            default => 'Some written off',
        };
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

        if ($this->refundMethod !== '') {
            $parts[] = 'Refunded by: '.(\App\Enums\SalePaymentMethod::tryFrom($this->refundMethod)?->label() ?? $this->refundMethod);
        }

        if ($this->cancelledOnly) {
            $parts[] = 'Cancelled returns';
        }

        return $parts ? implode('; ', $parts) : 'All records';
    }

    public function tableHeaders(): array
    {
        return ['Return', 'Date', 'Invoice', 'Customer', 'Items', 'Value', 'Cash Refund', 'Refunded By', 'Store Credit', 'Exchange', 'Off Dues', 'Stock', 'Reason', 'Late Reason', 'Status'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->returns()->map(function (SaleReturn $return) use ($forExcel) {
            $items = $return->items->map(fn (SaleReturnItem $item) => $item->product_name.' × '.Quantity::plain($item->quantity))->implode(', ');
            $money = [(float) $return->value_total, (float) $return->refund_cash];
            $settled = [(float) $return->refund_credit, (float) $return->refund_exchange, (float) $return->due_reduction];
            $rs = fn (float $v) => $v > 0 ? 'Rs '.number_format($v, 2) : '—';
            $text = fn (?string $v) => TableExportService::sanitizeCell($v ?? ($forExcel ? '' : '—'));

            return [
                $return->number(),
                $forExcel ? TableExport::excelDate($return->return_date) : $return->return_date->format('d M Y'),
                $return->sale?->invoiceNumber() ?? '—',
                TableExportService::sanitizeCell($return->customer?->name ?? 'Walk-in'),
                TableExportService::sanitizeCell($items),
                ...($forExcel ? $money : ['Rs '.number_format($money[0], 2), $rs($money[1])]),
                $return->refund_cash > 0 ? ($return->refund_method?->label() ?? 'Cash') : ($forExcel ? '' : '—'),
                ...($forExcel ? $settled : array_map($rs, $settled)),
                self::itemsOutcome($return),
                $text($return->reason),
                $text($return->late_reason),
                $return->isCancelled() ? 'Cancelled' : 'Active',
            ];
        })->all();
    }

    public function columnTypes(): array
    {
        return ['string', 'date', 'string', 'string', 'string', 'currency', 'currency', 'string', 'currency', 'currency', 'currency', 'string', 'string', 'string', 'string'];
    }
}
