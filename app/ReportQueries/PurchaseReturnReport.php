<?php

namespace App\ReportQueries;

use App\Enums\RecordStatus;
use App\Exports\TableExport;
use App\Models\PurchaseReturn;
use App\Models\Vendor;
use App\Services\TableExportService;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Purchase Returns: goods sent back to vendors in a period, one debit note
 * each. Cancelled returns stay on the list, marked, and are never counted.
 */
class PurchaseReturnReport
{
    /** @var Collection<int, PurchaseReturn>|null */
    protected ?Collection $cache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
        protected string $vendorId = '',
    ) {}

    public function query(): Builder
    {
        return PurchaseReturn::query()
            ->when($this->from, fn ($q) => $q->whereDate('return_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('return_date', '<=', $this->to))
            ->when($this->vendorId !== '', fn ($q) => $q->where('vendor_id', $this->vendorId));
    }

    /** @return Collection<int, PurchaseReturn> newest first */
    public function returns(): Collection
    {
        return $this->cache ??= $this->query()->with(['vendor', 'items'])->latest('return_date')->latest('id')->get();
    }

    /** @return array{count: int, value: float, vendors: int} active returns only */
    public function totals(): array
    {
        $active = $this->returns()->filter(fn (PurchaseReturn $return) => $return->status === RecordStatus::Active);

        return [
            'count' => $active->count(),
            'value' => round((float) $active->sum('total_value'), 2),
            'vendors' => $active->pluck('vendor_id')->unique()->count(),
        ];
    }

    public function filtersSummary(): string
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

        return $parts ? implode('; ', $parts) : 'All records';
    }

    public function tableHeaders(): array
    {
        return ['Debit Note', 'Vendor', 'Date', 'Items', 'Reason', 'Value', 'Status'];
    }

    public function tableRows(bool $forExcel): array
    {
        return $this->returns()->map(fn (PurchaseReturn $return) => [
            $return->number(),
            TableExportService::sanitizeCell($return->vendor?->name ?? '—'),
            $forExcel ? TableExport::excelDate($return->return_date) : $return->return_date->format('d M Y'),
            TableExportService::sanitizeCell($return->items->map(fn ($item) => $item->product_name.' × '.Quantity::plain($item->quantity))->implode(', ')),
            TableExportService::sanitizeCell($return->reasonLabel()),
            $forExcel ? (float) $return->total_value : 'Rs '.number_format($return->total_value, 2),
            $return->isCancelled() ? 'Cancelled' : 'Active',
        ])->all();
    }

    public function columnTypes(): array
    {
        return ['string', 'string', 'date', 'string', 'string', 'currency', 'string'];
    }
}
