<?php

namespace App\ReportQueries;

use App\Enums\ConsignmentStatus;
use App\Enums\RunOutcome;
use App\Exports\TableExport;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\RunSheetItem;
use App\Services\TableExportService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * A courier's finished parcels (Courier group C4): delivered against
 * returned, the COD collected and what was charged, by day, shipper or city;
 * and for riders, how many of their tries were delivered. Counted on the day
 * a parcel was delivered or handed back, in Pakistan, not the day it was booked.
 */
class CourierReport
{
    public const BY = ['day' => 'Day', 'shipper' => 'Shipper', 'city' => 'City', 'rider' => 'Rider'];

    /** @var list<array<string, mixed>>|null */
    protected ?array $cache = null;

    public function __construct(protected string $by = 'day', protected string $from = '', protected string $to = '')
    {
        $this->by = isset(self::BY[$by]) ? $by : 'day';
    }

    /** @return array{0: ?string, 1: ?string} the period in UTC */
    protected function bounds(): array
    {
        $at = fn (string $date, string $edge) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? CarbonImmutable::parse($date, 'Asia/Karachi')->{$edge}()->utc()->toDateTimeString() : null;

        return [$at($this->from, 'startOfDay'), $at($this->to, 'endOfDay')];
    }

    /** Delivered and returned are read apart, each by its own date, so a week costs a week's parcels and not every parcel ever carried. */
    protected function finished(): QueryBuilder
    {
        [$from, $to] = $this->bounds();
        $done = fn (ConsignmentStatus $status, string $at) => Consignment::query()->where('consignments.status', $status->value)
            ->when($from, fn ($q) => $q->where('consignments.'.$at, '>=', $from))->when($to, fn ($q) => $q->where('consignments.'.$at, '<=', $to))
            ->toBase()->select(['consignments.status', "consignments.{$at} as done_at", 'consignments.customer_id', 'consignments.city_name', 'consignments.cod_amount', 'consignments.charged_amount']);

        return DB::query()->fromSub($done(ConsignmentStatus::Delivered, 'delivered_at')->unionAll($done(ConsignmentStatus::Returned, 'returned_at')), 'finished');
    }

    /** @return list<array{label: string|Carbon, delivered: int, failed: int, rate: ?float, cod: float, charges: float}> failed: returned parcels, or a rider's tries that didn't deliver */
    public function rows(): array
    {
        return $this->cache ??= $this->by === 'rider' ? $this->riders() : $this->parcels();
    }

    protected function parcels(): array
    {
        // Pakistan is five hours ahead all year.
        $key = ['day' => 'DATE(DATE_ADD(done_at, INTERVAL 5 HOUR))', 'shipper' => 'customer_id', 'city' => 'city_name'][$this->by];
        $rows = $this->finished()->selectRaw("{$key} as k, SUM(status = 'delivered') as delivered, SUM(status = 'returned') as failed, SUM(CASE WHEN status = 'delivered' THEN cod_amount ELSE 0 END) as cod, SUM(COALESCE(charged_amount, 0)) as charges")
            ->groupByRaw($key)->get();
        $names = $this->by === 'shipper' ? Customer::withoutGlobalScopes()->whereIn('id', $rows->pluck('k')->filter())->get()->mapWithKeys(fn (Customer $c) => [$c->id => $c->business_name ?: $c->name]) : collect();
        $rows = $rows->map(fn ($row) => $this->row(match ($this->by) {
            'day' => Carbon::parse($row->k),
            'shipper' => $row->k === null ? 'Walk-ins' : (string) ($names[$row->k] ?? 'Removed shipper'),
            default => (string) $row->k,
        }, $row));

        return ($this->by === 'day' ? $rows->sortByDesc('label') : $rows->sortByDesc(fn (array $row) => $row['delivered'] + $row['failed']))->values()->all();
    }

    /** By run sheet: every try at a delivery counts, and a return trip to a shipper isn't one. */
    protected function riders(): array
    {
        [$from, $to] = $this->bounds();
        $rows = RunSheetItem::query()->join('run_sheets', 'run_sheets.id', '=', 'run_sheet_items.run_sheet_id')->join('consignments', 'consignments.id', '=', 'run_sheet_items.consignment_id')
            ->where('run_sheet_items.is_return', false)->whereIn('run_sheet_items.outcome', [RunOutcome::Delivered->value, RunOutcome::Failed->value])
            ->when($from, fn ($q) => $q->where('run_sheet_items.done_at', '>=', $from))->when($to, fn ($q) => $q->where('run_sheet_items.done_at', '<=', $to))
            ->selectRaw("run_sheets.courier_rider_id as k, SUM(run_sheet_items.outcome = 'delivered') as delivered, SUM(run_sheet_items.outcome = 'failed') as failed, SUM(CASE WHEN run_sheet_items.outcome = 'delivered' THEN consignments.cod_amount ELSE 0 END) as cod, 0 as charges")
            ->groupBy('run_sheets.courier_rider_id')->toBase()->get();
        $names = CourierRider::query()->with('employee')->whereIn('id', $rows->pluck('k'))->get()->mapWithKeys(fn (CourierRider $rider) => [$rider->id => $rider->name()]);

        return $rows->map(fn ($row) => $this->row((string) ($names[$row->k] ?? 'Rider'), $row))->sortByDesc('delivered')->values()->all();
    }

    protected function row(string|Carbon $label, object $row): array
    {
        [$delivered, $failed] = [(int) $row->delivered, (int) $row->failed];

        return ['label' => $label, 'delivered' => $delivered, 'failed' => $failed, 'rate' => self::rate($delivered, $failed), 'cod' => round((float) $row->cod, 2), 'charges' => round((float) $row->charges, 2)];
    }

    protected static function rate(int $delivered, int $failed): ?float
    {
        return $delivered + $failed === 0 ? null : round($delivered / ($delivered + $failed) * 100, 1);
    }

    /** @return array{delivered: int, failed: int, rate: ?float, cod: float, charges: float} */
    public function totals(): array
    {
        $rows = collect($this->rows());
        [$delivered, $failed] = [(int) $rows->sum('delivered'), (int) $rows->sum('failed')];

        return ['delivered' => $delivered, 'failed' => $failed, 'rate' => self::rate($delivered, $failed), 'cod' => round((float) $rows->sum('cod'), 2), 'charges' => round((float) $rows->sum('charges'), 2)];
    }

    public function filtersSummary(): string
    {
        if (! $this->from && ! $this->to) {
            return 'By '.mb_strtolower(self::BY[$this->by]).', all records';
        }

        return 'By '.mb_strtolower(self::BY[$this->by]).': '.($this->from ? Carbon::parse($this->from)->format('d M Y') : 'earliest').' – '.($this->to ? Carbon::parse($this->to)->format('d M Y') : 'latest');
    }

    public function tableHeaders(): array
    {
        return $this->by === 'rider' ? ['Rider', 'Delivered', 'Not Delivered', 'Delivered %', 'COD Collected'] : [self::BY[$this->by], 'Delivered', 'Returned', 'Delivered %', 'COD Collected', 'Charges'];
    }

    public function tableRows(bool $forExcel): array
    {
        $rs = fn (float $v) => $forExcel ? $v : 'Rs '.number_format($v, 2);

        return array_map(fn (array $row) => [
            $row['label'] instanceof Carbon ? ($forExcel ? TableExport::excelDate($row['label']) : $row['label']->format('d M Y')) : TableExportService::sanitizeCell($row['label']),
            $forExcel ? $row['delivered'] : number_format($row['delivered']),
            $forExcel ? $row['failed'] : number_format($row['failed']),
            $row['rate'] === null ? '—' : $row['rate'].'%',
            $rs($row['cod']),
            ...($this->by === 'rider' ? [] : [$rs($row['charges'])]),
        ], $this->rows());
    }

    public function columnTypes(): array
    {
        return [$this->by === 'day' ? 'date' : 'string', 'integer', 'integer', 'string', 'currency', ...($this->by === 'rider' ? [] : ['currency'])];
    }
}
