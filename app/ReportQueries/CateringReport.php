<?php

namespace App\ReportQueries;

use App\Enums\CateringStatus;
use App\Models\CateringEvent;
use App\Models\SaleItem;
use App\Services\TableExportService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Event profit and loss: each catering event in a period with what it was
 * billed and what its food cost (the ingredients its recipes took at billing,
 * frozen on the bill's lines, as on Gross Profit), so what it made and what
 * that is per head. Events not billed yet show what their deposits hold and
 * have no profit until they are. Cancelled events are left out.
 */
class CateringReport
{
    /** @var list<array<string, mixed>>|null */
    protected ?array $cache = null;

    public function __construct(
        protected string $from = '',
        protected string $to = '',
    ) {}

    /**
     * @return list<array{reference: string, title: string, date: Carbon, customer: string, status: CateringStatus, guests: int, billed: ?float, foodCost: ?float, profit: ?float, perHead: ?float, deposits: float}>
     */
    public function rows(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $events = CateringEvent::query()
            ->with(['customer', 'sale'])
            ->where('status', '!=', CateringStatus::Cancelled->value)
            ->when($this->from, fn ($q) => $q->whereDate('event_date', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('event_date', '<=', $this->to))
            ->orderBy('event_date')
            ->orderBy('id')
            ->get();

        $costs = SaleItem::query()
            ->whereIn('sale_id', $events->pluck('sale_id')->filter())
            ->selectRaw('sale_id, SUM(COALESCE(line_cost, ROUND(COALESCE(cost_price, 0) * quantity, 2))) as cost')
            ->groupBy('sale_id')
            ->toBase()
            ->pluck('cost', 'sale_id');

        return $this->cache = $events->map(function (CateringEvent $event) use ($costs) {
            // A cancelled bill leaves the event with nothing billed.
            $billed = $event->sale && ! $event->sale->isCancelled() ? (float) $event->sale->total : null;
            $cost = $billed !== null ? round((float) ($costs[$event->sale_id] ?? 0), 2) : null;
            $guests = $event->billedGuests();
            $profit = $billed !== null ? round($billed - $cost, 2) : null;

            return [
                'reference' => $event->reference(),
                'title' => $event->title,
                'date' => $event->event_date,
                'customer' => $event->customer?->name ?? '—',
                'status' => $event->status,
                'guests' => $guests,
                'billed' => $billed,
                'foodCost' => $cost,
                'profit' => $profit,
                'perHead' => $profit !== null && $guests > 0 ? round($profit / $guests, 2) : null,
                'deposits' => $billed === null ? $event->depositsLeft() : 0.0,
            ];
        })->all();
    }

    /** @return array{events: int, billedEvents: int, billed: float, foodCost: float, profit: float, deposits: float} */
    public function totals(): array
    {
        $rows = collect($this->rows());
        $billed = $rows->whereNotNull('billed');

        return [
            'events' => $rows->count(),
            'billedEvents' => $billed->count(),
            'billed' => round((float) $billed->sum('billed'), 2),
            'foodCost' => round((float) $billed->sum('foodCost'), 2),
            'profit' => round((float) $billed->sum('profit'), 2),
            'deposits' => round((float) $rows->sum('deposits'), 2),
        ];
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'All records';
        }

        $from = $this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest';
        $to = $this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest';

        return "Event date: {$from} – {$to}";
    }

    public function tableHeaders(): array
    {
        return ['Event', 'Date', 'Customer', 'Status', 'Guests', 'Billed', 'Food Cost', 'Profit', 'Per Head', 'Deposits Held'];
    }

    public function tableRows(bool $forExcel): array
    {
        $rs = fn (?float $v) => $v === null ? ($forExcel ? null : '—') : ($forExcel ? $v : 'Rs '.number_format($v, 2));

        return array_map(fn (array $row) => [
            TableExportService::sanitizeCell($row['reference'].' '.$row['title']),
            $forExcel ? \App\Exports\TableExport::excelDate($row['date']) : $row['date']->format('d M Y'),
            TableExportService::sanitizeCell($row['customer']),
            $row['status']->label(),
            $forExcel ? $row['guests'] : (string) $row['guests'],
            $rs($row['billed']),
            $rs($row['foodCost']),
            $rs($row['profit']),
            $rs($row['perHead']),
            $rs($row['deposits'] > 0 ? $row['deposits'] : null),
        ], $this->rows());
    }

    public function columnTypes(): array
    {
        return ['string', 'date', 'string', 'string', 'integer', 'currency', 'currency', 'currency', 'currency', 'currency'];
    }
}
