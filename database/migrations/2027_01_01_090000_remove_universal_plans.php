<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every business group sells only its own plans (owner, 2026-12-18): the
 * universal plans (no business_group) go, and so does any plan still sold
 * to the old "service_trades" group, which split into salon_fitness and
 * repair_centres with no single home for its plans.
 *
 * shops.plan_id restricts deletes, so a shop on one of these plans is first
 * left without a plan (and without the custom price it paid for it); invoices
 * and plan moves null their own plan_id on delete. Pre-launch, so nothing is
 * moved onto a group plan: the admin picks one per shop from its page.
 *
 * Not reversible: the deleted plans' prices and feature lists aren't kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $plans = DB::table('plans')
            ->where(fn ($query) => $query->whereNull('business_group')->orWhere('business_group', 'service_trades'))
            ->pluck('id');

        if ($plans->isEmpty()) {
            return;
        }

        DB::table('shops')->whereIn('plan_id', $plans)->update(['plan_id' => null, 'custom_plan_price' => null]);
        DB::table('plans')->whereIn('id', $plans)->delete();
    }

    public function down(): void
    {
        // The deleted plans can't be brought back.
    }
};
