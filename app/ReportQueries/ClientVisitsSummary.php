<?php

namespace App\ReportQueries;

use App\Enums\SaleLineKind;
use App\Models\CheckIn;
use App\Models\Customer;
use App\Models\SaleItem;
use App\Services\TableExportService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Client visits across the whole shop in a period (ClientVisits is one
 * client's page): a visit is a day the client had a service, membership or
 * package session on a bill, or checked in. Two on the same day are one
 * visit. Spend is what those service lines came to.
 */
class ClientVisitsSummary
{
    /** @var list<array<string, mixed>>|null */
    protected ?array $cache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /** @return list<array{id: int, name: string, phone: ?string, visits: int, services: int, checkIns: int, spend: float, lastVisit: string}> most visits first */
    public function rows(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        // Through whereHas, so Sale's own scopes (not cancelled, the branch switcher) apply.
        $lines = SaleItem::query()
            ->where('line_kind', '!=', SaleLineKind::Product->value)
            ->whereHas('sale', fn ($q) => $q->whereNotNull('customer_id')
                ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
                ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to)))
            ->with('sale:id,customer_id,created_at')
            ->get(['id', 'sale_id', 'line_total']);

        $checkIns = CheckIn::query()
            ->whereNotNull('customer_id')
            ->when($this->from, fn ($q) => $q->whereDate('checked_in_at', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('checked_in_at', '<=', $this->to))
            ->get(['customer_id', 'checked_in_at']);

        $day = fn ($at) => Carbon::parse($at)->timezone('Asia/Karachi')->toDateString();
        $byClient = [];

        foreach ($lines as $line) {
            $id = (int) $line->sale->customer_id;
            $byClient[$id]['days'][$day($line->sale->created_at)] = true;
            $byClient[$id]['services'] = ($byClient[$id]['services'] ?? 0) + 1;
            $byClient[$id]['spend'] = ($byClient[$id]['spend'] ?? 0.0) + (float) $line->line_total;
        }

        foreach ($checkIns as $checkIn) {
            $id = (int) $checkIn->customer_id;
            $byClient[$id]['days'][$day($checkIn->checked_in_at)] = true;
            $byClient[$id]['checkIns'] = ($byClient[$id]['checkIns'] ?? 0) + 1;
        }

        $customers = Customer::query()->whereIn('id', array_keys($byClient))->get(['id', 'name', 'phone'])->keyBy('id');

        return $this->cache = collect($byClient)
            ->filter(fn ($row, $id) => $customers->has($id))
            ->map(fn (array $row, int $id) => [
                'id' => $id,
                'name' => $customers[$id]->name,
                'phone' => $customers[$id]->phone,
                'visits' => count($row['days']),
                'services' => $row['services'] ?? 0,
                'checkIns' => $row['checkIns'] ?? 0,
                'spend' => round($row['spend'] ?? 0.0, 2),
                'lastVisit' => max(array_keys($row['days'])),
            ])
            ->sortBy([['visits', 'desc'], ['spend', 'desc'], ['name', 'asc']])
            ->values()
            ->all();
    }

    /** @return array{clients: int, visits: int, spend: float} */
    public function totals(): array
    {
        $rows = collect($this->rows());

        return ['clients' => $rows->count(), 'visits' => (int) $rows->sum('visits'), 'spend' => round((float) $rows->sum('spend'), 2)];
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
        return ['Client', 'Phone', 'Visits', 'Services', 'Check-ins', 'Spend', 'Last Visit'];
    }

    public function tableRows(bool $forExcel): array
    {
        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['name']),
            TableExportService::sanitizeCell((string) ($row['phone'] ?? '')),
            ...array_map(fn ($v) => $forExcel ? $v : (string) $v, [$row['visits'], $row['services'], $row['checkIns']]),
            $forExcel ? $row['spend'] : 'Rs '.number_format($row['spend'], 2),
            $forExcel ? \App\Exports\TableExport::excelDate(Carbon::parse($row['lastVisit'])) : Carbon::parse($row['lastVisit'])->format('d M Y'),
        ], $this->rows());
    }

    public function columnTypes(): array
    {
        return ['string', 'string', 'integer', 'integer', 'integer', 'currency', 'date'];
    }
}
