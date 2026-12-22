<?php

namespace App\Support;

use App\Enums\CompanyTool;
use Illuminate\Support\Facades\DB;

/**
 * Company plan rows that only the plans an admin ticks them in may have. A
 * plan leaves on a row it doesn't mention, so a migration adds each one
 * unticked to the plans there are (raw rows, so a later change to Plan can't
 * break an old migration), and a new plan starts with them unticked too.
 */
final class CompanyPlanRows
{
    /** The tools a Company plan only has once an admin ticks them. */
    public const TICKED_BY_HAND = [
        CompanyTool::Tasks, CompanyTool::Proposals, CompanyTool::Deliverables, CompanyTool::ClientPortal, CompanyTool::ProductionPlanning,
        CompanyTool::Warehouse, CompanyTool::Quality, CompanyTool::Capacity, CompanyTool::Maintenance,
    ];

    /** @return list<string> their plan row keys */
    public static function tickedByHand(): array
    {
        return array_map(PlanCatalogue::toolKey(...), self::TICKED_BY_HAND);
    }

    public static function untick(string ...$keys): void
    {
        foreach (DB::table('plans')->where('business_group', 'company')->get(['id', 'feature_flags']) as $plan) {
            $flags = json_decode($plan->feature_flags ?? '', true) ?: [];
            DB::table('plans')->where('id', $plan->id)->update(['feature_flags' => json_encode($flags + array_fill_keys($keys, false))]);
        }
    }

    /** A placeholder number for a new row on every Company plan that has none yet; the admin changes it in the Plan editor. */
    public static function limit(string $key, int $limit): void
    {
        foreach (DB::table('plans')->where('business_group', 'company')->get(['id', 'limits']) as $plan) {
            $limits = json_decode($plan->limits ?? '', true) ?: [];
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode($limits + [$key => $limit])]);
        }
    }
}
