<?php

namespace App\ReportQueries;

use App\Enums\InspectionStage;
use App\Enums\InspectionStatus;
use App\Enums\RecordStatus;
use App\Enums\RejectReason;
use App\Models\Inspection;
use App\Models\Product;
use App\Models\ProductionReject;
use App\Models\ProductionRun;
use App\Models\Vendor;
use App\Support\Quantity;

/**
 * Defect rates over a period, from inspections and production rejects:
 *
 * - bySupplier(): each supplier's goods inspected on arrival, product by
 *   product (so quantities share a unit), how much failed and the rate;
 * - byReason(): how often each reason came up, on arrival and in production.
 *
 * Dated by the day the goods arrived or were made. Cancelled ones are left out.
 */
class DefectRates
{
    public function __construct(protected string $from, protected string $to) {}

    /** @return list<array{vendor: ?Vendor, product: ?Product, lots: int, received: int|float, rejected: int|float, rate: float}> */
    public function bySupplier(): array
    {
        $rows = Inspection::query()->where('stage', InspectionStage::Incoming->value)->where('status', InspectionStatus::Done->value)
            ->whereBetween('received_on', [$this->from, $this->to])
            ->selectRaw('vendor_id, product_id, COUNT(*) as lots, SUM(quantity) as received, SUM(rejected) as rejected')
            ->groupBy('vendor_id', 'product_id')->get();
        $vendors = Vendor::query()->whereIn('id', $rows->pluck('vendor_id')->filter())->get()->keyBy('id');
        $products = Product::query()->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'vendor' => $vendors->get($row->vendor_id),
            'product' => $products->get($row->product_id),
            'lots' => (int) $row->lots,
            'received' => Quantity::normalize($row->received),
            'rejected' => Quantity::normalize($row->rejected ?? 0),
            'rate' => (float) $row->received > 0 ? round((float) $row->rejected / (float) $row->received * 100, 1) : 0.0,
        ])->sortBy([fn ($a, $b) => $b['rate'] <=> $a['rate'], fn ($a, $b) => strcmp((string) $a['vendor']?->name, (string) $b['vendor']?->name)])->values()->all();
    }

    /** @return list<array{reason: RejectReason, incoming: int, production: int}> how many lots or runs each reason came up in */
    public function byReason(): array
    {
        $incoming = Inspection::query()->where('stage', InspectionStage::Incoming->value)->where('status', InspectionStatus::Done->value)
            ->whereBetween('received_on', [$this->from, $this->to])->whereNotNull('reject_reason')
            ->selectRaw('reject_reason, COUNT(*) as times')->groupBy('reject_reason')->pluck('times', 'reject_reason');
        $production = ProductionReject::query()
            ->whereIn('production_run_id', ProductionRun::query()->where('status', '!=', RecordStatus::Cancelled->value)->whereBetween('made_on', [$this->from, $this->to])->select('id'))
            ->selectRaw('reason, COUNT(DISTINCT production_run_id) as times')->groupBy('reason')->pluck('times', 'reason');
        $rows = [];

        foreach (RejectReason::cases() as $reason) {
            $row = ['reason' => $reason, 'incoming' => (int) ($incoming[$reason->value] ?? 0), 'production' => (int) ($production[$reason->value] ?? 0)];

            if ($row['incoming'] + $row['production'] > 0) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
