<?php

namespace App\ReportQueries;

use App\Actions\CodDeposits;
use App\Actions\CodRemittances;
use App\Enums\ConsignmentStatus;
use App\Enums\ManifestStatus;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\CourierManifest;
use App\Services\TableExportService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How a courier network's branches and routes are doing (Courier Network N4),
 * for head office. By branch: what it booked, what it delivered or sent back,
 * how long that took, and what is waiting there now. By route: the trips
 * between two branches, how long they took and what went missing. Counted per
 * branch in the database, so it costs the same for ten parcels or a million
 * outside the period.
 */
class CourierNetworkReport
{
    public const BY = ['branch' => 'Branch', 'route' => 'Route'];

    /** Not finished this long after it was booked: worth asking about. */
    public const SLOW_DAYS = 4;

    /** @var list<array<string, mixed>>|null */
    protected ?array $cache = null;

    public function __construct(protected int $shopId, protected string $by = 'branch', protected string $from = '', protected string $to = '')
    {
        $this->by = isset(self::BY[$by]) ? $by : 'branch';
    }

    /** @return array{0: string, 1: string} the period in UTC; it always has two ends, so it never reads every parcel ever carried */
    protected function bounds(): array
    {
        $day = fn (string $date) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? CarbonImmutable::parse($date, 'Asia/Karachi') : null;
        $to = $day($this->to) ?? CarbonImmutable::now('Asia/Karachi');
        $from = $day($this->from) ?? $to->subDays(30);

        return [$from->startOfDay()->utc()->toDateTimeString(), $to->endOfDay()->utc()->toDateTimeString()];
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return $this->cache ??= $this->by === 'route' ? $this->routes() : $this->branches();
    }

    protected function parcels(): \Illuminate\Database\Query\Builder
    {
        return DB::table('consignments')->where('consignments.shop_id', $this->shopId);
    }

    /** @return Collection<int, string> */
    protected function names(): Collection
    {
        return Branch::withoutGlobalScopes()->where('shop_id', $this->shopId)->orderByDesc('is_main')->orderBy('name')->pluck('name', 'id');
    }

    /** @return list<array{label: string, booked: int, delivered: int, returned: int, rate: ?float, days: ?float, slow: int, missing: int, cod: float}> */
    protected function branches(): array
    {
        $between = $this->bounds();
        // The branch that had it in the end: a parcel handed back at its destination counts there, not where it was booked.
        $at = 'COALESCE(destination_branch_id, branch_id)';
        // Named, because MySQL otherwise reads every parcel by its branch.
        $booked = $this->parcels()->forceIndex('consignments_booked_index')->whereBetween('created_at', $between)->where('status', '!=', ConsignmentStatus::Cancelled->value)->groupBy('branch_id')->selectRaw('branch_id as k, COUNT(*) as n')->pluck('n', 'k');
        $delivered = $this->parcels()->where('status', ConsignmentStatus::Delivered->value)->whereBetween('delivered_at', $between)->groupByRaw($at)
            ->selectRaw("{$at} as k, COUNT(*) as n, AVG(TIMESTAMPDIFF(MINUTE, created_at, delivered_at)) as minutes")->get()->keyBy('k');
        $returned = $this->parcels()->where('status', ConsignmentStatus::Returned->value)->whereBetween('returned_at', $between)->groupByRaw($at)->selectRaw("{$at} as k, COUNT(*) as n")->pluck('n', 'k');

        // Now, whatever the period.
        $open = $this->parcels()->whereIn('status', ConsignmentStatus::openValues())->groupByRaw('COALESCE(current_branch_id, branch_id)')
            ->selectRaw('COALESCE(current_branch_id, branch_id) as k, SUM(created_at < ?) as slow, SUM(missing_since IS NOT NULL) as missing', [now()->subDays(self::SLOW_DAYS)->toDateTimeString()])->get()->keyBy('k');
        $withRiders = CodDeposits::outstanding($this->shopId)->whereNull('forwarded_to')->groupByRaw('COALESCE(current_branch_id, branch_id)')->selectRaw('COALESCE(current_branch_id, branch_id) as k, SUM(cod_amount) as cash')->toBase()->pluck('cash', 'k');
        $atBranch = CodRemittances::waiting($this->shopId)->groupBy('branch_id')->selectRaw('branch_id as k, SUM(counted) as cash')->toBase()->pluck('cash', 'k');

        return $this->names()->map(function (string $name, int $id) use ($booked, $delivered, $returned, $open, $withRiders, $atBranch) {
            [$done, $back] = [(int) ($delivered[$id]->n ?? 0), (int) ($returned[$id] ?? 0)];

            return [
                'label' => $name, 'booked' => (int) ($booked[$id] ?? 0), 'delivered' => $done, 'returned' => $back,
                'rate' => $done + $back === 0 ? null : round($done / ($done + $back) * 100, 1),
                'days' => $done === 0 ? null : round((float) $delivered[$id]->minutes / 1440, 1),
                'slow' => (int) ($open[$id]->slow ?? 0), 'missing' => (int) ($open[$id]->missing ?? 0),
                'cod' => round((float) ($withRiders[$id] ?? 0) + (float) ($atBranch[$id] ?? 0), 2),
            ];
        })->filter(fn (array $row) => $row['booked'] + $row['delivered'] + $row['returned'] + $row['slow'] + $row['missing'] > 0 || $row['cod'] > 0)->values()->all();
    }

    /** Trips that left in the period. Late scanning-in counts as missing until it turns up. @return list<array{label: string, trips: int, parcels: int, hours: ?float, open: int, missing: int}> */
    protected function routes(): array
    {
        $names = $this->names();
        $between = $this->bounds();
        $trips = CourierManifest::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('status', '!=', ManifestStatus::Cancelled->value)->whereBetween('sent_at', $between);
        // Never scanned off the trip and still not found, loose or inside a bag that didn't come. (Closing a trip takes its number off them.)
        $lost = fn (string $line, string $parcel) => DB::table('courier_manifests')->join('courier_manifest_items as line', 'line.courier_manifest_id', '=', 'courier_manifests.id')->join('consignments', $parcel, '=', $line)
            ->where('courier_manifests.shop_id', $this->shopId)->whereBetween('courier_manifests.sent_at', $between)->whereNull('line.received_at')->whereNotNull('consignments.missing_since')
            ->groupBy('courier_manifests.from_branch_id', 'courier_manifests.to_branch_id')->selectRaw("CONCAT(courier_manifests.from_branch_id, '-', courier_manifests.to_branch_id) as k, COUNT(DISTINCT consignments.id) as n")->pluck('n', 'k');
        [$loose, $bagged] = [$lost('line.consignment_id', 'consignments.id'), $lost('line.courier_bag_id', 'consignments.courier_bag_id')];

        return $trips->groupBy('from_branch_id', 'to_branch_id')->toBase()
            ->selectRaw('from_branch_id, to_branch_id, COUNT(*) as trips, SUM(parcel_count) as parcels, AVG(TIMESTAMPDIFF(MINUTE, sent_at, closed_at)) as minutes, SUM(closed_at IS NULL) as still_open')->get()
            ->map(fn ($row) => [
                'label' => ($names[$row->from_branch_id] ?? 'A removed branch').' to '.($names[$row->to_branch_id] ?? 'a removed branch'),
                'trips' => (int) $row->trips, 'parcels' => (int) $row->parcels, 'hours' => $row->minutes === null ? null : round((float) $row->minutes / 60, 1),
                'open' => (int) $row->still_open, 'missing' => (int) ($loose[$row->from_branch_id.'-'.$row->to_branch_id] ?? 0) + (int) ($bagged[$row->from_branch_id.'-'.$row->to_branch_id] ?? 0),
            ])->sortByDesc('parcels')->values()->all();
    }

    public function filtersSummary(): string
    {
        [$from, $to] = array_map(fn (string $at) => Carbon::parse($at, 'UTC')->timezone('Asia/Karachi')->format('d M Y'), $this->bounds());

        return 'By '.mb_strtolower(self::BY[$this->by]).': '.$from.' – '.$to;
    }

    public function tableHeaders(): array
    {
        return $this->by === 'route'
            ? ['Route', 'Trips', 'Parcels', 'Hours on the Road', 'Not Closed Yet', 'Missing Now']
            : ['Branch', 'Booked', 'Delivered', 'Returned', 'Delivered %', 'Days to Deliver', 'Open Over '.self::SLOW_DAYS.' Days', 'Missing Now', 'COD Not at Head Office'];
    }

    public function tableRows(bool $forExcel): array
    {
        $n = fn (int $v) => $forExcel ? $v : number_format($v);
        $or = fn (?float $v, string $unit = '') => $v === null ? '—' : $v.$unit;

        return array_map(fn (array $row) => $this->by === 'route'
            ? [TableExportService::sanitizeCell($row['label']), $n($row['trips']), $n($row['parcels']), $or($row['hours']), $n($row['open']), $n($row['missing'])]
            : [TableExportService::sanitizeCell($row['label']), $n($row['booked']), $n($row['delivered']), $n($row['returned']), $or($row['rate'], '%'), $or($row['days']), $n($row['slow']), $n($row['missing']), $forExcel ? $row['cod'] : 'Rs '.number_format($row['cod'], 2)], $this->rows());
    }

    public function columnTypes(): array
    {
        return $this->by === 'route' ? ['string', 'integer', 'integer', 'string', 'integer', 'integer'] : ['string', 'integer', 'integer', 'integer', 'string', 'string', 'integer', 'integer', 'currency'];
    }
}
