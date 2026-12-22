<?php

namespace App\Support;

use App\Exceptions\UsageLimitReached;
use App\Models\Shop;
use App\Services\Billing\Entitlements;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces plan rows' own limits (PlanCounters) where the record is made:
 * a model listed there can't be created for a shop that is at its plan's
 * limit for the row that counts it, whichever screen, action, import, job
 * or API made it. Only the shop's plan group's rows apply, so a production
 * run counts against a bakery's "Production" row and never a factory's.
 */
final class PlanLimitGuard
{
    protected static bool $paused = false;

    /** Runs $work without limit checks: a new shop's starter records (a kitchen's first station) come with the shop. */
    public static function withoutChecks(callable $work): mixed
    {
        $was = self::$paused;
        self::$paused = true;

        try {
            return $work();
        } finally {
            self::$paused = $was;
        }
    }

    public static function register(): void
    {
        $models = array_unique(array_column(PlanCounters::all(), 'model'));

        foreach ($models as $model) {
            $model::creating(fn (Model $record) => self::check($record));
        }
    }

    public static function check(Model $record): void
    {
        if (self::$paused) {
            return;
        }

        $shopId = $record->getAttribute('shop_id');

        if ($shopId === null || ($shop = Shop::find($shopId)) === null || $shop->plan_id === null || ($group = $shop->plan?->business_group) === null) {
            return;
        }

        $entitlements = app(Entitlements::class);

        foreach (PlanCatalogue::rowsFor($group) as $row) {
            $counter = $row->limitKey === null ? PlanCounters::for($row->key) : null;

            if ($counter === null || $counter['model'] !== $record::class) {
                continue;
            }

            $limit = $entitlements->rowLimit($shop, $row);

            if ($limit !== null && PlanCounters::wouldExceed($record, $shop->id, $row->key, $limit)) {
                throw UsageLimitReached::forRow($row, $limit);
            }
        }
    }
}
