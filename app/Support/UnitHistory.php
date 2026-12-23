<?php

namespace App\Support;

use App\Models\JobCard;
use App\Models\JobCardItem;
use Illuminate\Support\Collection;

/**
 * Every job a repair workshop has done on one unit, found by the unit's own
 * number (serial, chassis or registration, JobCardItem::unit_ref), newest
 * first, whoever brought it in. Cancelled jobs are listed too, marked as such,
 * so a unit that keeps coming back shows plainly.
 */
class UnitHistory
{
    /** A unit has a handful of visits; this bounds a mistyped short number that matches many. */
    public const LIMIT = 100;

    /** @return Collection<int, JobCard> each with the matching unit as ->matchedItem */
    public static function for(int $shopId, string $ref, ?int $exceptJobId = null): Collection
    {
        $ref = JobCardItem::normalizeRef($ref);

        if ($ref === null) {
            return collect();
        }

        $items = JobCardItem::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->where('unit_ref', $ref)
            ->when($exceptJobId, fn ($q) => $q->where('job_card_id', '!=', $exceptJobId))
            ->orderByDesc('job_card_id')
            ->limit(self::LIMIT)
            ->get()
            ->keyBy('job_card_id');

        if ($items->isEmpty()) {
            return collect();
        }

        return JobCard::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->whereIn('id', $items->keys())
            ->with(['customer' => fn ($q) => $q->withoutGlobalScopes(), 'technician' => fn ($q) => $q->withoutGlobalScopes(), 'lines', 'items'])
            ->orderByDesc('received_on')
            ->orderByDesc('id')
            ->get()
            ->each(fn (JobCard $job) => $job->setRelation('matchedItem', $items->get($job->id)));
    }

    /**
     * How many other jobs each of these units has had, for the job card's "History" links.
     *
     * @param  Collection<int, JobCardItem>  $items
     * @return array<string, int> unit_ref => earlier jobs
     */
    public static function counts(int $shopId, Collection $items, int $exceptJobId): array
    {
        $refs = $items->pluck('unit_ref')->filter()->unique()->values();

        if ($refs->isEmpty()) {
            return [];
        }

        return JobCardItem::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->whereIn('unit_ref', $refs)
            ->where('job_card_id', '!=', $exceptJobId)
            ->selectRaw('unit_ref, COUNT(DISTINCT job_card_id) AS jobs')
            ->groupBy('unit_ref')
            ->pluck('jobs', 'unit_ref')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
